# Sofar Energy Manager für IP-Symcon

Modbus-TCP-Modul für SOFAR HYD. Der erste Teststand unterstützt die Kennung SP2 mit 14 Stellen, Hardware V001, Firmware V121202 auf allen drei Controllern und Protokoll 1.24. Bei anderer Kennung bricht die Abfrage ab. Der Modulstand ist experimentell. Hardware-Schreibtests sind noch offen.

## Einrichten

1. In der Symcon-Modulverwaltung `https://github.com/Sol-IoTiv/symcon-sofar-energy-manager.git` hinzufügen. Eine Instanz „Sofar Energy Manager“ anlegen.
2. IPv4-Adresse, TCP-Port und Geräteadresse der Modbus-TCP-Verbindung eintragen. Das Gateway muss zusätzliche kurzzeitige Verbindungen unterstützen. Ein reiner RTU-Tunnel genügt nicht.
3. Unter **Vorhandene Symcon-Messwerte mitnutzen** die bereits abgefragten Variablen in den angegebenen Einheiten auswählen. Netzbezug hat negatives Vorzeichen. Änderungen übernehmen und **Jetzt auslesen** wählen.
4. Unter der Instanz Zeitpunkt, Messquellen und Betriebsart kontrollieren. Die Anzeige behält bei einem Fehler die letzten Werte bei. Quellen älter als 120 Sekunden werden bei der nächsten Prüfung gekennzeichnet.

Vorhandene Messwerte kommen über Symcon-Variablenaktualisierungen (`VM_UPDATE`). Das Modul fragt diese Messwerte kein zweites Mal beim Wechselrichter ab. Ohne Zuordnung liest es den jeweiligen Registerblock direkt. Standardmäßig aktualisiert ein Timer alle 60 Sekunden Geräteinformationen, Speicherparameter, Betriebsart, die aktuell ausgewählte Zeit- und Tarifregel sowie die Grenzwerte für Spitzenkappung. Das kleinste automatische Intervall beträgt 10 Sekunden. Bei 0 bleiben außerhalb einer laufenden Netzladung nur manuelle Abfragen und die Symcon-Aktualisierungen aktiv.

## Einmalige Netzladung ab 0.2.0

Die einmalige Netzladung ist ein separater Auftrag für **80 % Ziel-SOC bei 1.000 W**. Die Entladegrenzen werden nie beschrieben. Ein hoher Mindest-SOC allein füllt keinen leeren Speicher. Während der Ladung kann auch PV-Leistung beitragen. Die tatsächliche Leistung hängt unter anderem von BMS und Betriebszustand ab.

1. Eigenverbrauch und eine deaktivierte Tarifregel 0 mit 1.000 W sind erforderlich. Diese Version setzt DOD 20 % und EOD 90 % voraus. Sie bricht bei unplausibler Geräteuhr, unpassenden Werten oder einem bereits erreichten Ziel ab.
2. **Heute** oder **morgen um 23:59 Uhr** als spätestes Ende wählen. Bei morgigem Ende enthält die Regel beide Kalendertage, jeweils 00:00–23:59 Uhr. Sie wird erst durch den bestätigten Start wirksam. Kein Auftrag über den Jahreswechsel.
3. **Netzladung prüfen · nur lesen** zeigt die geplante Änderung und bei erlaubten manuellen Tests einen 60 Sekunden gültigen Startcode. Nur Regel 0 wird ausgelesen. Vor dem Start am Wechselrichter prüfen, dass alle übrigen Tarifregeln aus sind. Die Prüfung im Formular bestätigen, den Code eintippen und „Netzladung starten“ bestätigen. Es entstehen Stromkosten.
4. Das Modul sichert den kompletten ursprünglichen Regelblock in einem Symcon-Attribut. Nach erfolgreicher Rücklesung der befristeten Regel 0 schaltet es auf Tarifzeit. Anschließend die tatsächliche Ladeleistung und den SOC kontrollieren. Der Status allein weist keinen Energiefluss nach.
5. Die Überwachung liest spätestens alle 60 Sekunden auch bei sonst deaktiviertem Timer. Bei Ziel, Zeitende, einem erkannten Sonderbetriebszustand oder manuellem Stopp stellt sie zuerst Eigenverbrauch, anschließend die ursprüngliche Regel wieder her. Laufende Aufträge blockieren die Einzeltests. Das Deaktivieren manueller Tests beendet einen laufenden Auftrag nicht. Dafür „Netzladung stoppen und zurückstellen“ verwenden.

**Bei Störungen** bleiben Datum, Wochentage, Zeitfenster und Ladeziel im Gerät hinterlegt. Die Tarifregel enthält keine Jahreszahl. Ohne erfolgreiche Rückstellung könnte sie in späteren Jahren wieder greifen. Bei Kommunikationsausfall, einem abgebrochenen Start oder einem Konflikt die tatsächliche Betriebsart und Regel am Wechselrichter prüfen. Eine fremde Änderung wird nicht überschrieben. Nach unbestätigter Rückstellung gibt es keinen blinden Schreibwiederholungsversuch. Nach Prüfung kann der manuelle Stopp erneut angefordert werden. Die Instanz bis zum bestätigten Abschluss weder löschen noch umkonfigurieren.

## Manuelle Einzeltests

Schreiben ist bei neuen Instanzen ausgeschaltet. Die Messvariablen sind reine Anzeigen. Nur ein ausdrücklich gestarteter Ladeauftrag erlaubt anschließend die automatische Rückstellung. Nur vertrauenswürdigen Benutzern Zugriff auf die Konsole und Symcon-API geben. Der Bestätigungscode schützt vor Fehlbedienung und ersetzt keine Zugriffsrechte.

- **Tarifziel** ändert ausschließlich das SOC-Ziel der ausgewählten Regel 0 im Eigenverbrauch. Die Regel bleibt ein- oder ausgeschaltet wie zuvor. Der Bereich ist auf 30–100 % beschränkt. Der gesamte 16-Wort-Block wird mit unveränderten übrigen Parametern und Übernahmeflag übertragen. Diese Einstellung kann dauerhaft gespeichert werden. Kein zyklisches Schreiben.
- **Betriebsart** unterstützt Eigenverbrauch, Tarifzeit, Zeitplan und Spitzenkappung. Tarifzeit und Zeitplan erfordern eine passende eingeschaltete Regel 0. Vor dem Wechsel alle am Wechselrichter hinterlegten Regeln und Schwellen prüfen. Auch andere Regeln können wirksam werden und Netzladung oder Entladung auslösen.
- SOC, DOD und EOD bleiben Messwerte. Batterieparameter, Passivmodus, Inselbetrieb, Generator, Netzschutz und freie Registerzugriffe sind vom Schreiben ausgeschlossen.

**Ablauf** In der Instanz die manuellen Tests zulassen und speichern. Auftrag und Sollwert wählen. „Vorschau ohne Schreiben“ liest das Gerät neu. Vorherigen Wert für eine spätere Rückstellung notieren. Nur wenn die angezeigte Änderung gewünscht ist, den sechsstelligen Code binnen 60 Sekunden eingeben und einmal senden. Bei veränderten Einstellungen oder falschem Code eine neue Vorschau erstellen.

Die Bestätigung verbraucht die Vorschau. Das Modul vergleicht Gerätekennung und Konfigurationsblöcke erneut, prüft den Betriebszustand und sendet höchstens einen FC16-Befehl. Anschließend prüft es Antwort und Registerinhalt per FC03. Es prüft weder die physische Leistungsänderung noch die dauerhafte Speicherung nach Neustart. Bei unklarer Rückmeldung zuerst am Gerät nachsehen. Keine automatische Wiederholung und keine automatische Rückstellung.

## Offline-Test

```sh
php tests/grid.php
```

Die Tests für Protokoll und Netzladung nutzen einen synthetischen Modbus-Datenstrom ohne Netzwerkzugriff. Sie prüfen Skalierung, Schreibgrenzen, ungültige Änderungen, Bestätigungsfrist, Rücklesung und Wiederherstellung.

## Protokollgrundlage

SOFAR G3, Tabellen V1.22 und V1.29 sowie Protokollbeschreibung V1.38. Funktionsumfang und Register können je nach Gerät und Firmware abweichen. Siehe [SOFAR Download Center](https://downloads.sofarsolar.eu/?_search=hyd) und [Modbus User Guide](https://manuals.plus/m/2ee9b3a9462f202a1cef6555a4b137a25c9a733051cb8acf25a9c843dbfb73a7).
