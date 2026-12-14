# Sofar Energy Manager für IP-Symcon

Modbus-TCP-Modul für SOFAR HYD. Der erste Teststand unterstützt die Kennung SP2 mit 14 Stellen, Hardware V001, Firmware V121202 auf allen drei Controllern und Protokoll 1.24. Bei anderer Kennung bricht die Abfrage ab. Der Modulstand ist experimentell. Hardware-Schreibtests sind noch offen.

## Einrichten

1. In der Symcon-Modulverwaltung `https://github.com/Sol-IoTiv/symcon-sofar-energy-manager.git` hinzufügen. Eine Instanz „Sofar Energy Manager“ anlegen.
2. IPv4-Adresse, TCP-Port und Geräteadresse der Modbus-TCP-Verbindung eintragen. Das Gateway muss zusätzliche kurzzeitige Verbindungen unterstützen. Ein reiner RTU-Tunnel genügt nicht.
3. Unter **Vorhandene Symcon-Messwerte mitnutzen** die bereits abgefragten Variablen in den angegebenen Einheiten auswählen. Netzbezug hat negatives Vorzeichen. Änderungen übernehmen und **Jetzt auslesen** wählen.
4. Unter der Instanz Zeitpunkt, Messquellen und Betriebsart kontrollieren. Die Anzeige behält bei einem Fehler die letzten Werte bei. Quellen älter als 120 Sekunden werden bei der nächsten Prüfung gekennzeichnet.

Vorhandene Messwerte kommen über Symcon-Variablenaktualisierungen (`VM_UPDATE`). Das Modul fragt diese Messwerte kein zweites Mal beim Wechselrichter ab. Ohne Zuordnung liest es den jeweiligen Registerblock direkt. Standardmäßig aktualisiert ein Timer alle 60 Sekunden Geräteinformationen, Speicherparameter, Betriebsart, die aktuell ausgewählte Zeit- und Tarifregel sowie die Grenzwerte für Spitzenkappung. Das kleinste automatische Intervall beträgt 10 Sekunden. Bei 0 bleiben nur manuelle Abfragen und die Symcon-Aktualisierungen aktiv.

## Manuelle Einzeltests

Schreiben ist bei neuen Instanzen ausgeschaltet. Es gibt keinen automatischen Schreibpfad und keine schaltbaren Messvariablen. Nur vertrauenswürdigen Benutzern Zugriff auf die Konsole und Symcon-API geben. Der Bestätigungscode schützt vor Fehlbedienung und ersetzt keine Zugriffsrechte.

- **Tarifziel** ändert ausschließlich das SOC-Ziel der ausgewählten Regel 0 im Eigenverbrauch. Die Regel bleibt ein- oder ausgeschaltet wie zuvor. Der Bereich ist auf 30–100 % beschränkt. Der gesamte 16-Wort-Block wird mit unveränderten übrigen Parametern und Übernahmeflag übertragen. Diese Einstellung kann dauerhaft gespeichert werden. Kein zyklisches Schreiben.
- **Betriebsart** unterstützt Eigenverbrauch, Tarifzeit, Zeitplan und Spitzenkappung. Tarifzeit und Zeitplan erfordern eine passende eingeschaltete Regel 0. Vor dem Wechsel alle am Wechselrichter hinterlegten Regeln und Schwellen prüfen. Auch andere Regeln können wirksam werden und Netzladung oder Entladung auslösen.
- SOC, DOD und EOD bleiben Messwerte. Batterieparameter, Passivmodus, Inselbetrieb, Generator, Netzschutz und freie Registerzugriffe sind vom Schreiben ausgeschlossen.

**Ablauf** In der Instanz die manuellen Tests zulassen und speichern. Auftrag und Sollwert wählen. „Vorschau ohne Schreiben“ liest das Gerät neu. Vorherigen Wert für eine spätere Rückstellung notieren. Nur wenn die angezeigte Änderung gewünscht ist, den sechsstelligen Code binnen 60 Sekunden eingeben und einmal senden. Bei veränderten Einstellungen oder falschem Code eine neue Vorschau erstellen.

Die Bestätigung verbraucht die Vorschau. Das Modul vergleicht Gerätekennung und Konfigurationsblöcke erneut, prüft den Betriebszustand und sendet höchstens einen FC16-Befehl. Anschließend prüft es Antwort und Registerinhalt per FC03. Es prüft weder die physische Leistungsänderung noch die dauerhafte Speicherung nach Neustart. Bei unklarer Rückmeldung zuerst am Gerät nachsehen. Keine automatische Wiederholung und keine automatische Rückstellung.

## Offline-Test

```sh
php tests/protocol.php
```

Der Test nutzt einen synthetischen Modbus-Datenstrom ohne Netzwerkzugriff. Er prüft Skalierung, Schreibgrenzen, ungültige Änderungen, Bestätigungsfrist und Rücklesung.

## Protokollgrundlage

SOFAR G3, Tabellen V1.22 und V1.29 sowie Protokollbeschreibung V1.38. Funktionsumfang und Register können je nach Gerät und Firmware abweichen. Siehe [SOFAR Download Center](https://downloads.sofarsolar.eu/?_search=hyd) und [Modbus User Guide](https://manuals.plus/m/2ee9b3a9462f202a1cef6555a4b137a25c9a733051cb8acf25a9c843dbfb73a7).
