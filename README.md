# Sofar Energy Manager für IP-Symcon

Modbus-TCP-Modul für SOFAR HYD. Der erste Teststand unterstützt die Kennung SP2 mit 14 Stellen, Hardware V001, Firmware V121202 auf allen drei Controllern und Protokoll 1.24. Bei anderer Kennung bricht die Abfrage ab. Der Modulstand ist experimentell. Hardware-Schreibtests sind noch offen.

## Instanzübersicht ab 0.4.0

Die Übersicht verwendet die letzte Abfrage. Das Öffnen des Formulars erzeugt keine Gerätekommunikation. **Jetzt auslesen** aktualisiert den Stand und verwirft wie bisher ausstehende Bestätigungen. Die Balken zeigen Akkustand und Auslastung der aktiven Bezugsgrenze. Bei Überschreitung steht der Mehrbezug in Watt daneben. Die Ladeleistung des Akkus und der saldierte Bezug am Hausanschluss können unterschiedlich sein.

- **Saison & Reserven** zeigt die Restladung bei Netz- und Inselbetrieb. Sommer und Winter sind aus Betriebsart und Reserven abgeleitet. Für die Anzeige Winter muss auch die gelesene Regel 0 mit passendem Ziel freigegeben sein. Der angezeigte Platz belegt nicht, welche Regel gerade greift.
- **Netzbezugsgrenze** zeigt den Grenzwert am Hausanschluss. Unter **Tarife** erscheinen die Eingaben erst nach dem Laden eines Platzes. Uhrzeiten, Gültigkeit und Tage stehen unter **Zeitfenster, Datum & Wochentage**.
- **Einmalige Netzladung** nennt bei einer Sperre die Ursache. Der Start erscheint nach einer gültigen Vorschau mit Schreibfreigabe. Stopp ist nur für einen gespeicherten Einzelauftrag sichtbar, auch bei Kommunikationsfehlern. Eine dauerhaft aktivierte Tarifzeit lässt sich über **Tarife** beenden.
- **Diagnose & Einzeltests** bündelt Abfragestatus, Registerabweichungen, Protokolle und manuelle Einzeltests. Bei einem neuen Aktionsfehler öffnet sich die Diagnose. Ältere Fehler bleiben nach einer erfolgreichen Abfrage im Verlauf einsehbar.
- **Einrichtung & Freigaben** enthält die Verbindung, Messquellen, Saisonvorgaben und Schreibrechte. Änderungen mit **Übernehmen** in Symcon speichern. Nach einem Update die Instanzkonfiguration neu öffnen.

## Einrichten

1. In der Symcon-Modulverwaltung `https://github.com/Sol-IoTiv/symcon-sofar-energy-manager.git` hinzufügen. Eine Instanz „Sofar Energy Manager“ anlegen.
2. IPv4-Adresse, TCP-Port und Geräteadresse der Modbus-TCP-Verbindung eintragen. Das Gateway muss zusätzliche kurzzeitige Verbindungen unterstützen. Ein reiner RTU-Tunnel genügt nicht.
3. Unter **Einrichtung & Freigaben → Messwerte aus Symcon** die bereits abgefragten Variablen in den angegebenen Einheiten auswählen. Netzbezug hat negatives Vorzeichen. Änderungen übernehmen und **Jetzt auslesen** wählen.
4. Unter der Instanz Zeitpunkt, Messquellen und Betriebsart kontrollieren. Die Anzeige behält bei einem Fehler die letzten Werte bei. Quellen älter als 120 Sekunden werden bei der nächsten Prüfung gekennzeichnet.

Vorhandene Messwerte kommen über Symcon-Variablenaktualisierungen (`VM_UPDATE`). Das Modul fragt diese Messwerte kein zweites Mal beim Wechselrichter ab. Ohne Zuordnung liest es den jeweiligen Registerblock direkt. Standardmäßig aktualisiert ein Timer alle 60 Sekunden Geräteinformationen, Speicherparameter, Betriebsart, die aktuell ausgewählte Zeit- und Tarifregel sowie die Grenzwerte für Spitzenkappung. Das kleinste automatische Intervall beträgt 10 Sekunden. Bei 0 bleiben außerhalb einer laufenden Netzladung nur manuelle Abfragen und die Symcon-Aktualisierungen aktiv.

## Saisonwechsel ab 0.3.2

Der Wechsel erfolgt nur nach einer manuellen Vorschau und Bestätigung. Installation, Übernehmen der Symcon-Einstellungen und Timer lösen keinen Saisonwechsel aus. Im Abschnitt **Einrichtung & Freigaben → Saisonvorgaben** stehen die gewünschten verbleibenden SOC-Werte für Netzbetrieb. Vor Änderungen zuerst die Batterie- und Anlagenfreigaben prüfen. **Betriebsart, Reserven und Passiv-Timeout lesen** zeigt den aktuellen Gerätestand.

| Auswahl | Betriebsart | Voreinstellung | Verhalten |
|---|---|---:|---|
| Manuell | unverändert | – | Keine Profilaktion. Einzelne Einstellungen bleiben separat bedienbar. |
| Sommer | Eigenverbrauch | 20 % Reserve, DOD 80 % | Tarifzeit beenden, Netzreserve setzen. PV-Überschuss kann sofort laden. |
| Winter | Tarifzeit | 80 % Reserve, DOD 20 % | Netzreserve setzen, dann Tarifzeit einschalten. Eine gespeicherte, freigegebene Regel 0 mit passendem Ziel muss ausgewählt sein. |

Die Netzreserve kann zwischen der bestehenden Inselreserve und 99 % liegen, im Sommer mindestens 10 %, im Winter mindestens 30 %. Der Wintertarif wird nicht automatisch umgeschrieben. Zeitfenster und Wochentage sowie alle weiteren freigegebenen Regeln prüfen. Netzladung kann Stromkosten verursachen. Die Profile lassen die Inselreserve, den EPS-Puffer, die Tarifblöcke und die PCC-Grenze unverändert. Eine zeitversetzte PV-Ladung, Prognoseregelung, eine Wallboxsteuerung und Passivmodus sind nicht Bestandteil der Profile.

1. Gewünschte Reserven in Symcon speichern. Unter **Saison & Reserven** das Ziel wählen und die Vorschau prüfen.
2. Für eine Änderung werden sowohl die allgemeine manuelle Schreibfreigabe als auch die separate, standardmäßig ausgeschaltete Freigabe für Saisonwechsel benötigt. Nach Änderungen der Eigenschaften die Vorschau neu erstellen. Die Bestätigung gilt einmalig für 60 Sekunden. Während der einmaligen Netzladung bleibt der Wechsel gesperrt.
3. Das Modul vergleicht die Geräteeinstellungen erneut. Wenn die Netzreserve geändert werden muss, wechselt es zuerst in Eigenverbrauch. Es überspringt unveränderte Schritte und bestätigt jeden Schreibvorgang durch Rücklesung. Bei einem Abbruch können vorherige Schritte bereits wirksam sein. Es gibt keinen automatischen Wiederholungsversuch und keine automatische Rückstellung. Betriebsart, Entladetiefen und Protokoll am Gerät prüfen und danach die separate Schreibfreigabe wieder deaktivieren.

**Technische Grenzen.** Nur SP2 mit der geprüften Firmware und Batterieauswahl 0, Adresse 1, Kommunikationsprofil 1. Für die Entladetiefe nutzt das Modul [den dokumentierten 16-Wort-Block ab 0x1044](https://manuals.plus/m/2ee9b3a9462f202a1cef6555a4b137a25c9a733051cb8acf25a9c843dbfb73a7). Nur die Netz-DOD 0x104D und das Übernahmeflag 0x1053 werden im gelesenen Block geändert. Die Prüfung vergleicht zweimal den 16-Wort-Block und die 19 gelesenen Batteriewörter einschließlich EPS. Der Schreibpfad ist am Simulator getestet. Rücklesung allein belegt weder die Wirkung am Akku noch die Speicherung nach Neustart.

Der Passiv-Timeout wird ausschließlich ausgelesen. Laut SOFAR deaktiviert der Wert 0 die Rückfallfunktion. Als Reaktion sind Standby und die vorherige Betriebsart beschrieben. Vor Nutzung mit externem Regler muss insbesondere geprüft werden, ob weitere Modbus-Abfragen die Ausfallerkennung beeinflussen.

## Netzbezugsbegrenzung ab 0.3.1

**Netzbezugsgrenze** verwaltet die Bezugsgrenze am Netzanschlusspunkt. Bei der Installation bleiben die Einstellungen am Wechselrichter unverändert. Der Grenzwert gilt für den Gesamtbezug in Watt. Die Ladeleistung einer Tarifregel wird separat eingestellt. Es erfolgt kein Wechsel der Betriebsart und keine Ansteuerung einer Wallbox.

1. **Netzbezugsgrenze lesen** lädt Freigabe und Wattwert vom Gerät. Der aktuelle Netzbezug wird für diese Anzeige direkt am SOFAR gelesen. Der Lesevorgang ersetzt die Eingaben.
2. Zum Aktivieren das Häkchen setzen und einen positiven Wattwert in 100-W-Schritten eintragen. Das Formular bildet den Registerbereich ab. Nur für die Anlage zulässige Werte verwenden. Zum Deaktivieren das Häkchen entfernen. Der im Gerät gespeicherte Wattwert bleibt dabei erhalten.
3. **Vorschau · nur lesen** vergleicht den Gerätestand mit der Eingabe. Zum Speichern muss manuelles Schreiben freigegeben sein. Die Anpassung ist in Eigenverbrauch und Tarifzeit möglich. Während eines einmaligen Ladeauftrags ist nur das Lesen möglich.
4. **Netzbezugsgrenze speichern** innerhalb von 60 Sekunden bestätigen. Die Vorschau gilt einmalig. Bei geänderten Eingaben oder Geräteeinstellungen erneut prüfen. Das Modul schreibt die beiden Installateurparameter `0x106A` (Freigabe) und `0x106B` (100 W pro Einheit) gemeinsam und prüft zweimal per FC03. Es wiederholt den Schreibbefehl auch bei fehlender Quittung nicht. Bei einer Abweichung die Diagnose und den tatsächlichen Gerätestand prüfen.

**Spielraum** zeigt den zusätzlich möglichen Netzbezug bis zur aktivierten Grenze. Bei 5.000 W Grenze und 3.800 W Bezug sind das 1.200 W. Bereits laufende Ladevorgänge sind im Bezug enthalten. PV-Einspeisung wird separat angezeigt. Der Spielraum sagt nichts über die aktuelle Ladefreigabe des Akkus aus. Die Variable unter der Instanz nutzt bei der regulären Abfrage den vorhandenen Netzmesswert und eine zusätzliche Leseabfrage für die beiden PCC-Register. Dafür gibt es keinen eigenen Timer und keine zyklischen Schreibzugriffe.

Laut [SOFAR-Handbuch, PCC Purchase Control](https://downloads.sofarsolar.eu/wp-content/uploads/sofar/Manuals/EN/HYD%205-20KTL-3PH_user%20manual_with%20SP-14-digit%20SN_2024-11-28_V8.3_en-EU.pdf#page=98) hat die Versorgung der Verbraucher Vorrang. Der Gesamtbezug kann die Grenze überschreiten. Die Einstellung ersetzt keinen Überlastschutz. Ob die Firmware die Tarifladung bei steigender Last entsprechend drosselt, muss anhand der realen Leistungswerte geprüft werden. Die Rücklesung bestätigt nur den Registerstand.

## Tarifverwaltung ab 0.3.0

Im Bereich **Tarife** lassen sich die vier Ladeplätze 0 bis 3 einzeln verwalten. Die Regeln gelten jährlich nach der Geräteuhr. In der Betriebsart Tarifzeit führt der Wechselrichter sie selbst aus, auch wenn Symcon ausfällt. Diese Funktion hat keinen eigenen Timer. Bei einem Ausfall während der Übertragung bitte den Stand am Wechselrichter kontrollieren.

1. **Aktuellen Platz lesen** lädt die am Gerät ausgewählte Regel ins Formular (nur FC03). Das Öffnen des Formulars speichert nichts. Ein neuer Lesevorgang verwirft den Entwurf.
2. Für einen anderen Platz die Nummer wählen und **Platz auswählen und laden** bestätigen. Das erfordert die Freigabe für manuelles Schreiben. Der Wechselrichter bekommt bei einem Wechsel nur die Platznummer (FC16, ein Wort ab 0x1120). Das Modul prüft zweimal die vollständige Rückmeldung. Die Auswahl schaltet keine Regel ein.
3. Freigabe, Start und Ende, Ziel-SOC (30–100 %), Akku-Ladeleistung (100–5.000 W), Kalenderzeitraum und Wochentage festlegen. Ein Winterzeitraum kann über den Jahreswechsel gehen. Ein tägliches Zeitfenster über Mitternacht auf zwei Regeln aufteilen. Bei belegten Plätzen die vorhandenen Daten prüfen. Nur einfache Laderegeln ohne Zusatzfunktionen werden unterstützt.
4. Im Eigenverbrauch **Regel speichern** wählen, **Vorschau · nur lesen** prüfen und innerhalb von 60 Sekunden **Geprüfte Aktion ausführen** bestätigen. Das Modul schreibt nur eine geänderte Regel (16 Wörter ab 0x1120 mit Übernahmeflag) und prüft die Rücklesung. Um eine Regel auszuschalten, die Freigabe entfernen und die Änderung genauso speichern.
5. Alle freigegebenen Regeln prüfen. Bei Überschneidungen hat die niedrigste Nummer Vorrang. Eine gespeicherte, freigegebene Regel laden, **Tarifzeit einschalten** wählen und erneut Vorschau und Bestätigung durchführen. Der Wechsel gilt für alle Regeln und kann Stromkosten verursachen. **Zurück zu Eigenverbrauch** beendet die Tarifzeit und erhält die Regeln.

Das SOC-Ziel gilt für die Netzladung im Zeitfenster. Eine gesonderte Einschaltschwelle, eine saisonale Änderung der Entladegrenzen und eine laufende Leistungsregelung nach Hauslast sind nicht enthalten. Die Ladeleistung ist keine Begrenzung des gesamten Netzbezugs. Die zulässigen Leistungsgrenzen von Akku und Wechselrichter beachten. Das Modul ändert weder DOD noch EOD.

**Zeitfenster beachten.** SOFAR beschreibt im [G3-Protokoll V1.29 im Firmwarepaket](https://downloads.sofarsolar.eu/wp-content/uploads/sofar/Firmware/_____Archie/HYD%205-20KTL-3PH_Firmware_V121202-BTS%205K%20BMS-V011526%20PCU-V011526%20BDU-V010010%20%28WIFI%20Logger%29.zip) bei Register `0x1124` eine Entladesperre nach Erreichen des Ladeziels. Bei ganztägiger Tarifzeit kann dadurch auch der Anteil oberhalb des Ziels im Akku bleiben. Für die eigene Firmware zunächst ein kurzes Fenster prüfen. Die vier Plätze orientieren sich am [HYD-Handbuch für SP mit 14 Stellen, Abschnitt 7.3.2](https://downloads.sofarsolar.eu/wp-content/uploads/sofar/Manuals/EN/HYD%205-20KTL-3PH_user%20manual_with%20SP-14-digit%20SN_2024-11-28_V8.3_en-EU.pdf).

Während eines einmaligen Ladeauftrags ist die Tarifverwaltung gesperrt. Vor einer späteren einmaligen Netzladung wieder Eigenverbrauch wählen, alle Regeln deaktivieren und Platz 0 laden. Bei einer Abweichung die letzte Aktion und das Modbus-Protokoll unter der Instanz prüfen. Unbestätigte Schreibvorgänge werden nicht automatisch wiederholt.

## Einmalige Netzladung mit zwei Eingaben ab 0.2.7

| Eingabe | Vorgabe | Bereich im Modul |
|---|---:|---:|
| Akku-Ladeleistung | 1.000 W | 100 bis 5.000 W |
| Laden bis SOC | 80 % | 30 bis 100 % |

Die Leistung ist ein Sollwert für den Akku. Hausverbrauch, PV-Ertrag und Verluste beeinflussen den tatsächlichen Netzbezug. Die Modulgrenze von 5.000 W ist keine Angabe zur Nennleistung der Anlage. Innerhalb der zulässigen Leistungsgrenzen von Wechselrichter und Speicher bleiben. Die Prüfung anhand von Batteriespannung und konfigurierter Ladestromgrenze kann die aktuelle Freigabe des Batteriemanagements nicht vorhersagen. Die Entladegrenzen bleiben unverändert.

1. Eigenverbrauch, eine ausgewählte, deaktivierte Tarifregel 0 mit 1 bis 5.000 W sowie DOD 20 % und EOD 90 % sind erforderlich. Am Wechselrichter prüfen, dass alle übrigen Tarifregeln aus sind. Die einmalige Netzladung prüft nur Regel 0. Für den Start muss manuelles Schreiben erlaubt sein.
2. Beide Werte eingeben und **Netzladung prüfen · nur lesen** wählen. Die Vorschau zeigt SOC, Ziel, Leistung und spätestes Ende nach Geräteuhr. Die Regel gilt heute und morgen jeweils von 00:00 bis 23:59 Uhr, am 31. Dezember nur noch am selben Tag. Bei unplausibler Geräteuhr oder bereits erreichtem Ziel bricht die Prüfung ab.
3. Innerhalb von 60 Sekunden **Netzladung starten** einmal betätigen und die Rückfrage bestätigen. Es entstehen Stromkosten. Bei geänderten Eingaben, geänderten Geräteeinstellungen oder abgelaufener Vorschau erneut prüfen. Ein Code ist nur für die separaten Einzeltests nötig.
4. Das Modul sichert den kompletten ursprünglichen Regelblock in einem Symcon-Attribut. Nach erfolgreicher Rücklesung der befristeten Regel 0 schaltet es auf Tarifzeit. Anschließend die tatsächliche Ladeleistung und den SOC kontrollieren. Der Status allein weist keinen Energiefluss nach.
5. Die Überwachung liest spätestens alle 60 Sekunden auch bei sonst deaktiviertem Timer. Bei Ziel, Zeitende, einem erkannten Sonderbetriebszustand oder manuellem Stopp stellt sie zuerst Eigenverbrauch, anschließend die ursprüngliche Regel wieder her. Laufende Aufträge blockieren die Einzeltests. Das Deaktivieren manueller Tests beendet einen laufenden Auftrag nicht. Dafür „Netzladung stoppen und zurückstellen“ verwenden.

**Bei Störungen** bleiben Datum, Wochentage, Zeitfenster und Ladeziel im Gerät hinterlegt. Die Tarifregel enthält keine Jahreszahl. Ohne erfolgreiche Rückstellung könnte sie in späteren Jahren wieder greifen. Bei Kommunikationsausfall, einem abgebrochenen Start oder einem Konflikt die tatsächliche Betriebsart und Regel am Wechselrichter prüfen. Eine fremde Änderung wird nicht überschrieben. Nach unbestätigter Rückstellung gibt es keinen blinden Schreibwiederholungsversuch. Nach Prüfung kann der manuelle Stopp erneut angefordert werden. Die Instanz bis zum bestätigten Abschluss weder löschen noch umkonfigurieren.

## Manuelle Einzeltests

Schreiben ist bei neuen Instanzen ausgeschaltet. Die Messvariablen sind reine Anzeigen. Nur ein ausdrücklich gestarteter Ladeauftrag erlaubt anschließend die automatische Rückstellung. Nur vertrauenswürdigen Benutzern Zugriff auf die Konsole und Symcon-API geben. Der Bestätigungscode schützt vor Fehlbedienung und ersetzt keine Zugriffsrechte.

- **Tarifziel** ändert ausschließlich das SOC-Ziel der ausgewählten Regel 0 im Eigenverbrauch. Die Regel bleibt ein- oder ausgeschaltet wie zuvor. Der Bereich ist auf 30–100 % beschränkt. Der gesamte 16-Wort-Block wird mit unveränderten übrigen Parametern und Übernahmeflag übertragen. Diese Einstellung kann dauerhaft gespeichert werden. Kein zyklisches Schreiben.
- **Betriebsart** unterstützt Eigenverbrauch, Tarifzeit, Zeitplan und Spitzenkappung. Tarifzeit und Zeitplan erfordern eine passende eingeschaltete Regel 0. Vor dem Wechsel alle am Wechselrichter hinterlegten Regeln und Schwellen prüfen. Auch andere Regeln können wirksam werden und Netzladung oder Entladung auslösen.
- Die Einzeltests ändern keine Batterieparameter. Nur das separat gesperrte Saisonprofil darf die Netz-DOD anpassen. Insel-DOD, Passivmodus, Inselbetrieb, Generator, Netzschutz und freie Registerzugriffe sind vom Schreiben ausgeschlossen.

**Ablauf** In der Instanz die manuellen Tests zulassen und speichern. Auftrag und Sollwert wählen. „Vorschau ohne Schreiben“ liest das Gerät neu. Vorherigen Wert für eine spätere Rückstellung notieren. Nur wenn die angezeigte Änderung gewünscht ist, den sechsstelligen Code binnen 60 Sekunden eingeben und einmal senden. Bei veränderten Einstellungen oder falschem Code eine neue Vorschau erstellen.

Die Bestätigung verbraucht die Vorschau. Das Modul vergleicht Gerätekennung und Konfigurationsblöcke erneut, prüft den Betriebszustand und sendet höchstens einen FC16-Befehl. Anschließend prüft es Antwort und Registerinhalt per FC03. Es prüft weder die physische Leistungsänderung noch die dauerhafte Speicherung nach Neustart. Bei unklarer Rückmeldung zuerst am Gerät nachsehen. Keine automatische Wiederholung und keine automatische Rückstellung.

## Zuordnung der Antworten und Vergleich beider Abfragen ab 0.2.6

Bei einer fremden Transaktions-ID (TID) verwirft das Modul die Antwort und schließt die TCP-Verbindung. Über eine neue Verbindung liest es die Gerätekennung und die Konfiguration. Die betroffene Leseprüfung beginnt vollständig neu. Bei einem bereits gesendeten Schreibbefehl erfolgt ausschließlich eine Kontrolle per FC03. Es gibt keine Wiederholung von FC16. Pro Schritt ist ein solcher Neuaufbau wegen fremder TID zulässig. Eine erneut fremde Antwort in diesem Schritt führt zum Abbruch.

Das Modul liest für jede Schreibprüfung den betroffenen Bereich direkt und zusätzlich im zusammenhängenden Konfigurationsblock. Es akzeptiert den neuen Zustand erst, wenn beide Antworten auf derselben Verbindung den Sollwert liefern und die übrige Konfiguration stimmt. Das gilt auch bei fehlender Quittung. Nur der alte und der neue Wert sowie beim Tarifblock ein noch gesetztes Übernahmeflag dürfen vorübergehend voneinander abweichen.

Die Prüffrist von 30 Sekunden läuft ab dem Senden des jeweiligen Befehls weiter. Bei vorübergehenden Widersprüchen liest das Modul im Zwei-Sekunden-Takt erneut. Der erste Widerspruch steht mit Adresse und beiden Messwerten im Schreibprotokoll. Bleiben die Werte widersprüchlich, zeigt auch die Registerdiagnose den Fehler. Ein Gerätewechsel, fremde Einstellungen, eine Modbus-Ausnahme oder ein ungültiges Telegramm brechen die Prüfung ab. Der normale Lesetakt bleibt unverändert.

## Verzögerte Übernahme der Tarifregel ab 0.2.4

Das Modul prüft nach dem Schreiben von Tarifregel 0 den ganzen Block `0x1120–0x112F` per FC03. Es liest alle zwei Sekunden bis zu 30 Sekunden lang, jeweils beim Aktivieren, beim Wiederherstellen und beim manuellen Tarifzieltest. Die Zeit läuft ab dem einmaligen Schreibversuch und umfasst die Wartezeit auf die Quittung. Die letzte Abfrage beginnt spätestens zum Fristende, die Antwort kann später eintreffen.

- Nur wenn alle 16 Wörter den erwarteten Werten entsprechen und das Übernahmeflag `0x112F` wieder 0 ist, wird der Schritt bestätigt. Das gilt auch nach einer Neuverbindung.
- Solange einzelne Register noch den vorherigen Wert zeigen oder das Übernahmeflag 1 ist, wartet das Modul. Fremde Werte, ein Fehlerstatus oder eine fehlgeschlagene Leseabfrage brechen den Schritt ab. Kein automatischer zweiter Schreibversuch.
- Vor der Freigabe müssen Gerätekennung und übrige Konfiguration stimmen. Vor dem Wechsel auf Tarifzeit prüft das Modul erneut die Batterie, den Betriebszustand und die Gültigkeit der ursprünglichen Startbestätigung. Bei unbestätigter Regel wird kein Moduswechsel angefordert.

Tarifregel und Modus haben eigene Prüffristen. Die Bedienung kann daher insgesamt etwa eine Minute zuzüglich der Geräteabfragen dauern. Gleich nach der Vorschau einmal starten und die Rückmeldung abwarten. Bei erfolgreicher Rücklesung zeigt das Schreibprotokoll „alle 16 Wörter identisch“, Anzahl der Prüfungen und Dauer.

## Verzögerte Moduswechsel ab 0.2.3

Nach dem einmaligen Schreibbefehl für Register `0x1110` prüft das Modul den Modus bis zu 30 Sekunden lang. Die Frist läuft ab dem Senden und umfasst auch die Wartezeit auf die Quittung. Solange noch der bisherige Modus gemeldet wird, liest das Modul im Zwei-Sekunden-Takt erneut. Zum Fristende erfolgt die letzte Prüfung. Eine laufende Geräteabfrage und die abschließende Kontrolle können die Antwortzeit des Formulars verlängern. Währenddessen ist der Zugriff auf die Instanz für weitere Befehle gesperrt.

Die Prüfung gilt für Tarifzeit, die Rückkehr zum Eigenverbrauch und manuelle Moduswechsel. Sie gilt mit Quittung und nach einem vollständigen Antwortausfall mit erfolgreicher Neuverbindung. Sobald der Zielmodus erscheint, müssen auch Gerätekennung und übrige Konfiguration stimmen. Das Schreibprotokoll nennt Soll- und Istmodus, Anzahl der Prüfungen und Dauer. Der reguläre Lesetakt bleibt unverändert.

Ein unerwarteter dritter Modus, eine ungültige Antwort oder eine geänderte übrige Konfiguration beendet den Schritt vorzeitig. Steht am Fristende noch der alte Modus an, meldet das Modul einen Fehler. Es wiederholt den Schreibbefehl nicht. Die vorhandene Überwachung eines bestätigten Ladeauftrags bleibt für die Rückstellung zuständig.

## Rücklesung bei fehlender Quittung ab 0.2.2

Nach jedem vollständig gesendeten FC16 wartet das Modul auf die Quittung. Wenn das Zeitlimit von drei Sekunden ohne ein einziges Antwortbyte abläuft, schließt es die alte TCP-Verbindung und verbindet sich einmal neu. Dann liest es über FC03 die Gerätekennung, Protokollversion und Konfiguration. Der Schreibbefehl wird dabei **kein zweites Mal gesendet**.

- Beim Tarifblock müssen alle 16 Wörter einschließlich des zurückgesetzten Übernahmeflags exakt stimmen. Beim Moduswechsel wird der neue Modus geprüft. Die anderen ausgelesenen Einstellungen müssen jeweils unverändert sein.
- Bei vollständiger Übereinstimmung zeigt das Schreibprotokoll „vollständig bestätigt ohne Quittung“. Nur ein bereits bestätigter Auftrag kann damit den nächsten Schritt erreichen. Vor dem Wechsel auf Tarifzeit gelten weiterhin die Prüfung des Betriebszustands, der Batterie und der Bestätigungsfrist.
- Bei Teilantwort, Gerätefehler, Verbindungsabbruch, unerwarteter Quittung oder einer nach Ablauf der Prüffrist verbleibenden Abweichung bricht der Schritt ab. Ein begonnener Ladeauftrag bleibt unter Überwachung. Die nächste Prüfung kann den ursprünglichen Zustand bestätigen oder die gesicherten Einstellungen unter den bisherigen Bedingungen wiederherstellen. Ein Einzeltest hat keine automatische Rückstellung.

Dies gilt auch beim Rückwechsel in den Eigenverbrauch und beim Wiederherstellen der Tarifregel. Jeder dieser Schritte hat einen eigenen Sollwert. Für die tatsächliche Ladeleistung weiterhin die Batteriemesswerte prüfen.

## Registerdiagnose ab 0.2.5

**Modbus · Registerabweichungen** speichert unter der Instanz die letzten vier fehlgeschlagenen Registervergleiche, den jüngsten zuerst. Eine erfolgreiche Rückstellung lässt den Eintrag erhalten. Die Diagnose verwendet die bereits gelesenen Werte. Es gibt keine zusätzlichen Modbus-Abfragen und keine gelockerten Prüfungen.

Jeder Eintrag nennt Zeitpunkt, Aktion und Prüfschritt. Für jedes abweichende Register zeigt er die Adresse in hexadezimaler und dezimaler Schreibweise, den Bereich und drei unskalierte Registerwerte. „Vorher“ ist der Ausgangswert des jeweiligen Schritts. „Soll“ ist der erwartete Wert bei der Rücklesung. „Ist“ ist der tatsächlich gelesene Wert derselben Prüfung. Erfolgreich geänderte Register erscheinen bei einem fehlgeschlagenen Gesamtvergleich separat unter „Wie angefordert geändert“.

| Bereich | Geprüfte Adressen im vollständigen Vergleich |
| --- | --- |
| Batterie | `0x1044–0x1056` |
| Betriebsart | `0x1110` |
| Zeitplan | `0x1111–0x111F` |
| Tarifregel | `0x1120–0x112F` |
| Spitzenkappung | `0x1130–0x1133` |

Bei einer Teilprüfung erscheinen nur Werte der geprüften Register. Eine geänderte Gerätekennung wird ohne Identitätsdaten gemeldet. Bei reinen Übertragungsfehlern ohne gültige Registerantwort bleibt die letzte Registerdiagnose stehen. Zum Zuordnen den Zeitstempel im Schreibprotokoll vergleichen. Frühere Versuche lassen sich nicht nachträglich auswerten.

## Modbus-Diagnose ab 0.2.1

Ergänzend stehen drei Textvariablen unter der Instanz.

- **Modbus · Schreibprotokoll** enthält bis zu vier Aktionen, die jüngste zuerst. Es umfasst Start, Stopp, bestätigte Einzeltests einschließlich gesperrter Versuche und automatische Rückstellungen mit Schreibversuch. Eine erfolgreiche Folgeabfrage löscht die Einträge nicht.
- **Modbus · Letzter Fehler** zeigt den letzten Fehler einschließlich abgewiesener Eingaben oder fehlgeschlagener Leseabfragen. Ein neuer Fehler ersetzt den vorigen. Bei einer Störung während eines Starts deshalb zusätzlich ins Schreibprotokoll schauen.
- **Modbus · Letzte manuelle Abfrage** dokumentiert „Jetzt auslesen“ sowie die Vorschauen. Damit lässt sich der Leseweg unabhängig von einem Schreibversuch prüfen.

**So liest man das Protokoll**

| Anzeige | Bedeutung |
| --- | --- |
| kein FC16 versucht | Diese Aktion hat keinen Schreibversuch begonnen. Die Vorprüfung, Freigabe und Verbindung prüfen. |
| versucht 1, quittiert 0, rückgelesen 0 | Keine bestätigte Übernahme. Die letzte Fehlermeldung und den Istzustand prüfen. |
| versucht 2, quittiert 0, rückgelesen 2 | Beide Sollzustände wurden nach Neuverbindung bestätigt. Die Quittungen fehlten. |
| quittiert 1, rückgelesen 0 | Adresse und Anzahl wurden bestätigt. Der anschließende FC03-Vergleich konnte die Sollwerte nicht bestätigen. |
| quittiert 2, rückgelesen 2 | Beide Blöcke wurden bestätigt. Ladeleistung und SOC separat prüfen. |

TID bezeichnet die Transaktionsnummer innerhalb der Aktion. Der Eintrag nennt Arbeitsschritt, Funktionscode, Startadresse und Registeranzahl. „Gesendet“ bezeichnet die lokal an den TCP-Stream übergebenen Bytes. Bei einer unterbrochenen Antwort zeigen MBAP-Kopf oder Antwortdaten, wie viele Bytes des betreffenden Teils eingetroffen sind. Zeiten in ms beziehen sich auf das einzelne Telegramm. Bei abweichenden Steuerwerten erscheinen die ersten Unterschiede mit Register, Soll und Ist. Die Diagnose speichert keine Rohtelegramme, Zugangsdaten, IP-Adressen, Bestätigungscodes oder Seriennummern.

Bei unklarer Rückmeldung zuerst eine frische Abfrage abwarten, Betriebsart und Tarifregel am Gerät kontrollieren und das Protokoll sichern. Keinen Schreibbefehl auf Verdacht wiederholen. Die Diagnose ändert weder die Fristen noch den Ablauf der Rückstellung. Sie kann Fehler aus früheren Modulversionen nicht nachträglich rekonstruieren.

## Offline-Test

```sh
php tests/overview.php
php tests/diagnostics.php
php tests/tariff.php
php tests/pcc.php
php tests/season.php
```

Die Tests für Protokoll und Netzladung nutzen einen synthetischen Modbus-Datenstrom ohne Netzwerkzugriff. Sie prüfen Skalierung, Schreibgrenzen, ungültige Änderungen, Bestätigungsfrist, Rücklesung und Wiederherstellung. Die Diagnosefälle simulieren unter anderem abgebrochene Antworten, falsche Quittungen, Ausnahmeantworten, Sollwertabweichungen und Verbindungsfehler.

Zusätzlich prüft `python tests/loopback.py` mit Python 3 und PHP im Suchpfad das Verhalten bei echten TCP-Zeitüberschreitungen. Alternativ kann der PHP-Pfad als erstes Argument angegeben werden. Die Server binden ausschließlich an die lokale Loopback-Adresse. Die Tests simulieren Start und Rückstellung bei 80 % mit und ohne Quittungen, verzögerte Moduswechsel, die schrittweise Übernahme der Tarifregel, das Ausbleiben des Zielmodus oder der Regelübernahme über 30 Sekunden und fremde Änderungen. Sie kontrollieren Zeitabstände und Anzahl der tatsächlich gesendeten Schreibbefehle. Weitere Fälle prüfen fremde Transaktionsnummern bei Lese- und Schreibantworten, Gerätewechsel, wiederholte Übertragungsfehler und kurzzeitige oder bleibende Unterschiede zwischen Direkt- und Blockabfrage.

Der Tarif-Test simuliert Auswahl, Jahreswechsel, Wochentage, ungültige Eingaben, abgelaufene Vorschauen, geänderte Geräteeinstellungen, Speichern, Deaktivierung und separate Betriebsartwechsel.

Der PCC-Test prüft die Umrechnung, Sperren, Messwerte, abgelaufene Vorschauen, den gemeinsamen Schreibbefehl, den Erhalt des Grenzwerts beim Ausschalten und die Diagnose bei abweichenden Rückmeldungen.

Der Saisontest simuliert die getrennten Schreibfreigaben, beide Wechselrichtungen, identische Profile, manipulierte oder abgelaufene Vorschauen und den Abbruch bei einer unerwarteten Änderung der Inselreserve.

## Protokollgrundlage

SOFAR G3, Tabellen V1.22 und V1.29 sowie Protokollbeschreibung V1.38. Funktionsumfang und Register können je nach Gerät und Firmware abweichen. Siehe [SOFAR Download Center](https://downloads.sofarsolar.eu/?_search=hyd) sowie die [Modbus-Spezifikation, Abschnitt 6.12](https://www.modbus.org/docs/Modbus_Application_Protocol_V1_1b3.pdf#page=30) und den [Modbus User Guide](https://manuals.plus/m/2ee9b3a9462f202a1cef6555a4b137a25c9a733051cb8acf25a9c843dbfb73a7).

## ❤️ Unterstützung

Wenn dir dieses Projekt hilft, kannst du [die Weiterentwicklung über PayPal unterstützen](https://paypal.me/pesensie).

<table>
  <tr>
    <td align="center">
      <a href="https://paypal.me/pesensie"><img src="imgs/paypal_logo.png" alt="Mit PayPal spenden" width="360"></a>
    </td>
    <td align="center">
      <a href="https://paypal.me/pesensie"><img src="imgs/paypal_qr.png" alt="QR-Code zu PayPal.Me für @pesensie" width="132"></a>
    </td>
  </tr>
</table>

> ☕ Vielen Dank für deine Unterstützung!
