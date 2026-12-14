"""Exercise the actual PHP socket timeout against synthetic localhost devices only."""
import concurrent.futures
import datetime
import pathlib
import socketserver
import struct
import subprocess
import sys
import threading
import time

ROOT = pathlib.Path(__file__).resolve().parents[1]
PHP = sys.argv[1] if len(sys.argv) > 1 else 'php'
CLIENT = r"""
date_default_timezone_set('UTC');
require 'SofarEnergyManager/SofarDevice.php';
$d=new SofarDevice();
$d->connect('127.0.0.1',(int)$argv[1],1);
$case=$argv[2];
$job=[];
$save=function($value)use(&$job){$job=$value;};
try {
    $old=$d->snapshot();
    $days=date('md')==='1231' ? 0 : 1;
    $plan=$d->gridPlan($old,$days);
    $d->startGrid($days,$plan['hash'],time()+60,$save);
    if ($case==='cycle' || str_starts_with($case,'delay_') || str_starts_with($case,'recover_') || $case==='restore_stuck') {
        if ($job['phase']!=='running') throw new Exception('Start failed');
        $result=$d->watchGrid($job,false,$save);
        if ($job || $old!==$d->snapshot()) throw new Exception('Restore failed');
        echo $result;
    }
} catch (RuntimeException $e) {
    echo 'Abbruch '.$e->getMessage();
} finally {
    echo ' | '.$d->report().' | '.$d->registerMismatch();
    $d->close();
}
"""


class Device(socketserver.StreamRequestHandler):
    def handle(self):
        sim = self.server
        sim.connections += 1
        self.connection.settimeout(10)
        while True:
            header = self.rfile.read(7)
            if not header:
                return
            tx, protocol, size, unit = struct.unpack('>HHHB', header)
            request = self.rfile.read(size - 1)
            fc, address, count = struct.unpack('>BHH', request[:5])
            sim.frames.append((sim.connections, fc, address, count))
            if protocol or unit != 1:
                return
            if fc == 3:
                if (sim.pending_rule and address <= 0x1120 and address+count >= 0x1130):
                    words, sent, delay = sim.pending_rule
                    elapsed = time.monotonic() - sent
                    sim.rule_probes[words[1]].append(elapsed)
                    if elapsed >= delay:
                        sim.reg.update(enumerate(words, 0x1120))
                        sim.pending_rule = None
                if address == 0x1110 and sim.pending:
                    target, sent, delay = sim.pending
                    elapsed = time.monotonic() - sent
                    sim.probes[target].append(elapsed)
                    if elapsed >= delay:
                        sim.reg[0x1110] = target
                        sim.pending = None
                        if sim.case == 'mode_conflict':
                            sim.reg[0x1124] = 77
                        if target == 1:
                            sim.reg[0x608] = sim.reg[0x668] = 80
                values = [sim.reg.get(address + k, 0) for k in range(count)]
                if address == 0x1110 and count == 36 and len(sim.writes) in (2, 3):
                    step = len(sim.writes)
                    # Inject stale data on the new connection. The entire previous pair is discarded.
                    if sim.case == 'mismatch_stuck' or (sim.case == 'recover_mixed' and sim.bad
                                                         and step not in sim.stale):
                        values[0] = 0 if step == 2 else 1
                        sim.stale.add(step)
                if (sim.case == 'recover_rule' and len(sim.writes) == 1
                        and address == 0x1110 and count == 36 and not sim.stale):
                    values[17] = 0
                    sim.stale.add(1)
                response = struct.pack('>BB' + 'H'*count, 3, 2*count, *values)
                if sim.case == 'failed_read' and sim.connections == 2:
                    return
            elif fc == 16:
                data = list(struct.unpack('>' + 'H'*count, request[6:]))
                if address == 0x1120 and count == 16 and data[15] == 1:
                    data[15] = 0
                elif address != 0x1110 or count != 1:
                    return
                sim.writes.append((sim.connections, address, data))
                if address == 0x1120 and sim.case.startswith('delay_'):
                    sim.pending_rule = (data, time.monotonic(), 7.5)
                    if sim.case == 'delay_partial_rule':
                        # An updated enable bit alone must never release the next write.
                        sim.reg[0x1121] = data[1]
                        sim.reg[0x112F] = 1
                elif address == 0x1120 and sim.case == 'restore_stuck' and data[1] == 0:
                    sim.pending_rule = (data, time.monotonic(), 60)
                elif address == 0x1110 and sim.case.startswith('delay_'):
                    delay = 7.5 if data[0] else 11.5
                    sim.pending = (data[0], time.monotonic(), delay)
                elif address == 0x1110 and sim.case in ('stuck', 'mode_conflict'):
                    sim.pending = (data[0], time.monotonic(), 60 if sim.case == 'stuck' else 1)
                elif address == 0x1110 and sim.case == 'foreign':
                    sim.reg[0x1110] = 4
                elif sim.case != 'ignored':
                    sim.reg.update(enumerate(data, address))
                if sim.case == 'identity':
                    sim.reg[0x448] ^= 1
                elif sim.case == 'config':
                    sim.reg[0x104D] = 19
                elif sim.case == 'word':
                    sim.reg[0x1124] = 79
                elif sim.case == 'commit':
                    sim.reg[0x112F] = 1
                elif sim.case == 'partial':
                    self.wfile.write(header[:3])
                elif (sim.case in ('cycle', 'restore_stuck') or sim.case.startswith('recover_')) and address == 0x1110 and data == [1]:
                    sim.reg[0x608] = sim.reg[0x668] = 80
                if ((sim.case.startswith('recover_') and not (sim.case == 'recover_mixed' and len(sim.writes) == 2))
                        or sim.case in ('tid_twice', 'tid_identity', 'mismatch_stuck')
                        or sim.case in ('delay_ack', 'foreign', 'stuck', 'mode_conflict', 'restore_stuck')
                        or (sim.case == 'delay_mixed' and address == 0x1120 and data[1] == 0)
                        or (sim.case == 'delay_mixed' and address == 0x1110 and data == [0])):
                    response = request[:5]
                else:
                    # Each unacknowledged write must be followed by a fresh socket.
                    sim.silent.add(len(sim.frames)-1)
                    continue
            else:
                return
            inject = ((sim.case in ('recover_mixed', 'tid_twice', 'tid_identity') and fc == 3
                       and len(sim.writes) == 2 and address == 0x1110 and count == 1)
                      or (sim.case == 'recover_ack' and fc == 16 and address == 0x1120)
                      or (sim.case == 'recover_block' and fc == 3 and address == 0x1044 and len(sim.writes) == 1)
                      or (sim.case == 'recover_sensor' and fc == 3 and address == 0x0608)
                      or (sim.case == 'recover_snapshot' and fc == 3 and address == 0x44))
            if inject and (not sim.bad or sim.case == 'tid_twice'):
                sim.bad.add(len(sim.frames)-1)
                tx = 247
                if sim.case == 'tid_identity':
                    sim.reg[0x448] ^= 1
            self.wfile.write(struct.pack('>HHHB', tx, 0, len(response)+1, unit)+response)


def run(item):
    case, needle = item
    with socketserver.TCPServer(('127.0.0.1', 0), Device) as sim:
        sim.connections, sim.writes, sim.frames = 0, [], []
        sim.case = case
        sim.bad, sim.stale = set(), set()
        sim.pending, sim.probes, sim.silent = None, {0: [], 1: []}, set()
        sim.pending_rule, sim.rule_probes = None, {0: [], 1: []}
        sim.reg = {0x44: 0x124, 0x104D: 20, 0x104E: 90, 0x404: 2,
                   0x644: 2000, 0x608: 9, 0x668: 9}
        ident = b'SP2DEMO0000000  V0010V1212020V1212020V121202'
        sim.reg.update(enumerate(struct.unpack('>22H', ident), 0x445))
        rtc = datetime.datetime.now(datetime.timezone.utc).strftime('%y %m %d %H %M %S')
        sim.reg.update(enumerate(map(int, rtc.split()), 0x42C))
        sim.reg.update(enumerate([0, 0, 512, 768, 98, 0, 1000, 257, 3103, 127], 0x1120))
        worker = threading.Thread(target=sim.serve_forever, daemon=True)
        worker.start()
        try:
            proc = subprocess.run([PHP, '-n', '-r', CLIENT, str(sim.server_address[1]), case],
                                  capture_output=True, timeout=75, cwd=ROOT, check=True)
            out = proc.stdout.decode('utf-8')
        finally:
            sim.shutdown()
            worker.join()
        cycle = case == 'cycle' or case.startswith(('delay_', 'recover_'))
        expected = [0x1120]
        if cycle or case == 'restore_stuck':
            expected += [0x1110, 0x1110, 0x1120]
        elif case in ('stuck', 'foreign', 'mode_conflict', 'mismatch_stuck', 'tid_twice', 'tid_identity'):
            expected.append(0x1110)
        if (needle not in out or ('Abbruch' in out) == cycle
                or [w[1] for w in sim.writes] != expected
                or sim.connections != (1 if case == 'partial' else 1 + len(sim.silent) + min(1, len(sim.bad)))):
            raise AssertionError((case, out, sim.writes, sim.connections))
        for index, frame in enumerate(sim.frames):
            if (index in sim.silent or (sim.bad and index == min(sim.bad))) and case != 'partial':
                if sim.frames[index+1] != (frame[0]+1, 3, 0x445, 22):
                    raise AssertionError((case, sim.frames))
        if case.startswith('recover_') and ('rückgelesen 4' not in out
                or (case != 'recover_rule' and 'Fremde Transaktions-ID 247' not in out)):
            raise AssertionError(out)
        if case == 'recover_mixed' and (sim.stale != {2, 3} or out.count('FC03 widersprüchlich') != 2):
            raise AssertionError(out)
        if case == 'tid_twice' and len(sim.bad) != 2:
            raise AssertionError(out)
        if case == 'mode_conflict' and ('0x1124 (4388) · Tarifregel · vorher 80 · Soll 80 · Ist 77' not in out
                or '0x1110 (4368) · Betriebsart · vorher 0 · Soll 1 · Ist 1' not in out):
            raise AssertionError(out)
        if case == 'config' and '0x104D (4173) · Batterie · vorher 20 · Soll 20 · Ist 19' not in out:
            raise AssertionError(out)
        if case == 'identity' and ('Identitätsdaten ausgeblendet' not in out or 'SP2DEMO' in out):
            raise AssertionError(out)
        if case == 'cycle' and ('FC16 versucht 4, quittiert 0, rückgelesen 4' not in out
                                or out.count('vollständig bestätigt ohne Quittung') != 4):
            raise AssertionError(out)
        if case.startswith('delay_'):
            if out.count('bisheriger Modus') != 2 or 'rückgelesen 4' not in out:
                raise AssertionError(out)
            if (sim.pending_rule or out.count('alle 16 Wörter identisch') != 2
                    or out.count('Übernahme ausstehend') != 2):
                raise AssertionError((case, out, sim.rule_probes))
            for probes in [*sim.probes.values(), *sim.rule_probes.values()]:
                # Each verification now has a directed read and a block read.
                probes = [p for i,p in enumerate(probes) if i == 0 or p-probes[i-1] > 1]
                if len(probes) < 3 or any(abs(b-a-2) > 0.4 for a, b in zip(probes, probes[1:])):
                    raise AssertionError((case, sim.probes))
        if case == 'stuck' and not (29.8 <= sim.probes[1][-1] <= 31):
            raise AssertionError((case, sim.probes))
        if case == 'restore_stuck' and not (29.8 <= sim.rule_probes[0][-1] <= 31):
            raise AssertionError((case, sim.rule_probes))
        return 'OK '+case+' '+str({name: [round(p[-1], 1) for p in (values[1], values[0]) if p]
                                   for name, values in [('mode', sim.probes), ('rule', sim.rule_probes)]})


if __name__ == '__main__':
    cases = {'recover_mixed': 'Ladeziel erreicht', 'recover_ack': 'Ladeziel erreicht',
             'recover_block': 'Ladeziel erreicht', 'recover_rule': '0x1121 Direkt 1 Block 0',
             'recover_snapshot': 'Ladeziel erreicht', 'recover_sensor': 'Ladeziel erreicht',
             'tid_twice': 'Fremde Transaktions-ID 247', 'tid_identity': 'Gerät nach Neuverbindung gewechselt',
             'mismatch_stuck': 'Rücklesung abweichend nach 30 s',
             'delay_partial_rule': 'Ladeziel erreicht', 'restore_stuck': '0x1121 Soll 0 Ist 1',
             'delay_ack': 'Ladeziel erreicht', 'delay_silent': 'Ladeziel erreicht',
             'delay_mixed': 'Ladeziel erreicht', 'stuck': 'Rücklesung abweichend nach 30 s',
             'foreign': 'Unerwarteter Modus', 'mode_conflict': 'Konfiguration abweichend',
             'cycle': 'Ladeziel erreicht', 'ignored': '0x1121 Soll 1 Ist 0',
             'identity': 'Gerät nach Neuverbindung gewechselt', 'config': 'Weitere Einstellungen',
             'word': '0x1124 Soll 80 Ist 79', 'commit': '0x112F Soll 0 Ist 1',
             'partial': 'MBAP-Kopf 3/7', 'failed_read': 'FC03 (0x03) 0x0445'}
    with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
        jobs = {pool.submit(run, item): item[0] for item in cases.items()}
        failed = []
        for job in concurrent.futures.as_completed(jobs):
            try:
                print(job.result())
            except Exception as exc:
                failed.append(jobs[job])
                print('FAIL', jobs[job], repr(exc))
        if failed:
            raise AssertionError(failed)
