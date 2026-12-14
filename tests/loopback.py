"""Exercise the actual PHP socket timeout against synthetic localhost devices only."""
import concurrent.futures
import datetime
import pathlib
import socketserver
import struct
import subprocess
import sys
import threading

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
    if ($case==='cycle') {
        if ($job['phase']!=='running') throw new Exception('Start failed');
        $result=$d->watchGrid($job,false,$save);
        if ($job || $old!==$d->snapshot()) throw new Exception('Restore failed');
        echo $result;
    }
} catch (RuntimeException $e) {
    echo 'Abbruch '.$e->getMessage();
} finally {
    echo ' | '.$d->report();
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
                values = [sim.reg.get(address + k, 0) for k in range(count)]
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
                if sim.case != 'ignored':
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
                elif sim.case == 'cycle' and address == 0x1110 and data == [1]:
                    sim.reg[0x608] = sim.reg[0x668] = 80
                # Deliberately omit the acknowledgement. The client must close this
                # connection and use a new connection before any subsequent frame.
                continue
            else:
                return
            self.wfile.write(struct.pack('>HHHB', tx, 0, len(response)+1, unit)+response)


def run(item):
    case, needle = item
    with socketserver.TCPServer(('127.0.0.1', 0), Device) as sim:
        sim.connections, sim.writes, sim.frames = 0, [], []
        sim.case = case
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
                                  capture_output=True, timeout=30, cwd=ROOT, check=True)
            out = proc.stdout.decode('utf-8')
        finally:
            sim.shutdown()
            worker.join()
        expected = [0x1120, 0x1110, 0x1110, 0x1120] if case == 'cycle' else [0x1120]
        if (needle not in out or ('Abbruch' in out) != (case != 'cycle')
                or [w[1] for w in sim.writes] != expected
                or sim.connections != (1 if case == 'partial' else 1 + len(expected))):
            raise AssertionError((case, out, sim.writes, sim.connections))
        for index, frame in enumerate(sim.frames):
            if frame[1] == 16 and case != 'partial':
                if sim.frames[index+1] != (frame[0]+1, 3, 0x445, 22):
                    raise AssertionError((case, sim.frames))
        if case == 'cycle' and ('FC16 versucht 4, quittiert 0, rückgelesen 4' not in out
                                or out.count('vollständig bestätigt ohne Quittung') != 4):
            raise AssertionError(out)
        return 'OK '+case


if __name__ == '__main__':
    cases = {'cycle': 'Ladeziel erreicht', 'ignored': '0x1121 Soll 1 Ist 0',
             'identity': 'Gerät nach Neuverbindung gewechselt', 'config': 'Weitere Einstellungen',
             'word': '0x1124 Soll 80 Ist 79', 'commit': '0x112F Soll 0 Ist 1',
             'partial': 'MBAP-Kopf 3/7', 'failed_read': 'FC03 (0x03) 0x0445'}
    with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
        for result in pool.map(run, cases.items()):
            print(result)
