# Betrieb

Was die Seiten des Servers zeigen, wie Messdaten ankommen und wie ein Gerät
Kommandos und Dateien erhält.

- [Die Seiten](#die-seiten)
- [UDP-Listener](#udp-listener)
- [Geräte](#geräte)
- [Messdateien](#messdateien)
- [Aufträge an ein Gerät](#aufträge-an-ein-gerät)
- [Datei an ein Gerät](#datei-an-ein-gerät)
- [Datei vom Gerät holen](#datei-vom-gerät-holen)
- [Blockgrößen je Gerät](#blockgrößen-je-gerät)
- [Logs lesen](#logs-lesen)
- [Wartung](#wartung)
- [Sicherung und Wiederherstellung](#sicherung-und-wiederherstellung)

## Die Seiten

| Seite | Adresse | Inhalt |
|---|---|---|
| Startseite | `index.php` | Einstieg |
| Geräte & Logs | `admin/index.php` | UDP-Listener, Geräte mit Sessionzustand, Paketlogs, Gerät anlegen |
| Messdateien | `admin/files.php` | Empfangene Daten (RX) und Antworten (TX) je Gerät und Tag im Klartext |
| Auftrag an Gerät | `admin/servercmd.php?mac=…` | Kommando oder Datei für ein Gerät hinterlegen |
| Paketlog | `admin/log.php?…` | Eine Logdatei, 100 Einträge je Seite |

Alle Seiten unter `admin/` verlangen das Admin-Passwort. Eine Anmeldung gilt
acht Stunden; nach zehn Versuchen in einer Minute ist die Anmeldung kurz
gesperrt.

Geräte sprechen nur mit `utx.php` (HTTP) und dem UDP-Port. Sie brauchen keine
dieser Seiten.

## UDP-Listener

**Geräte & Logs** zeigt oben den Zustand:

| Anzeige | Bedeutung |
|---|---|
| LÄUFT | Der Listener nimmt Pakete an |
| ANGEHALTEN | Kein Listener; Geräte erreichen den Server nur über HTTP |
| STARTET / KEIN LEBENSZEICHEN | Der Prozess existiert, meldet sich aber nicht (kurz nach dem Start normal) |
| PORT BELEGT / NICHT STEUERBAR | Ein anderer Prozess hält den Port, z. B. der systemd-Dienst oder ein zweites Fenster |

**Anhalten**, **Starten** und **Neustarten** steuern den Listener dieser
Installation. Ein Neustart ist ungefährlich: Sessions und Zähler der Geräte
liegen in Dateien und bleiben erhalten. Nötig ist er nach einer Änderung an
`sw/local.php` und nach einem PHP-Update (vorher anhalten).

Es darf nur ein Listener je Installation laufen; ein zweiter beendet sich
sofort mit „Listener bereits gestartet“.

## Geräte

Jedes angelegte Gerät hat auf **Geräte & Logs** einen Abschnitt:

| Anzeige | Bedeutung |
|---|---|
| Keine Session | Das Gerät hat sich noch nicht gemeldet, oder seine Session wurde beendet |
| READY | Schlüsselaustausch erfolgt, das erste Datenpaket steht noch aus (Frist 60 s) |
| Aktiv · udp · TX 12 · RX 14 | Session in Betrieb; zuletzt genutzter Transport, Zähler der gesendeten und empfangenen Pakete |
| Abgelaufen | Die Session ist nicht mehr gültig; das Gerät baut beim nächsten Transfer eine neue auf |

> **Wichtig nach „Interne Daten löschen“**
>
> Der Server zeigt zunächst **Keine Session**. Sendet das Gerät noch mit der
> alten Session, bleiben diese Pakete ohne Antwort. **Nach drei erfolglosen
> Sendeversuchen baut das Gerät automatisch eine neue Session auf.** Eine
> erneute Provisionierung ist nicht erforderlich.

**Gerätedaten und Session (vertraulich)** zeigt PSK und Sitzungsschlüssel im
Klartext. Darunter stehen die Logdateien des Geräts und der Link **Auftrag an
das Gerät**.

Ein einzelnes Gerät entfernen: Listener anhalten, den Ordner des Geräts
unter `data/var/` löschen ([Datenablage](Datenablage.md#geräteordner)),
Listener starten. Seine Messdateien in `user/data/<mac>/` bleiben, bis sie
ebenfalls gelöscht werden.

## Messdateien

Für jeden vollständig empfangenen Block schreibt der Server eine Textdatei
(RX) und für seine Antwort eine zweite (TX). **Messdateien** zeigt sie nach
Gerät, Tag (UTC) und Richtung, die neueste zuerst; ein Klick auf die Uhrzeit
öffnet den Text. **Live-Ansicht starten** lädt alle 30 Sekunden die neueste
Datei.

Ein typischer Transfer eines Loggers, Status und neue Messwerte (gekürzt):

```text
UTC: 2026-12-17T16:35:44+00:00
Session: 0553771117c3
Ereignis: Data2Server-4
Transport: udp

Offset 0: Wire "S"
Status-Teil "0":
  STATUS: 4 (0x04; ALARM)
  COOKIE: 1796413739
  RUNTIME_SEC: 390 s
  FW: 0.0.7 (Rohwert 7)
  DEVTYPE: 99 (Testgerät)
Status-Teil "3":
  RSRP_DBM: -66 dBm
  RSRQ_DB: -11 dB

Offset 24: Wire "F"
Dateiname: "data.utd"
POS0: 13353; DATA: 58 Byte; nächster Offset: 13411
Dateiinhalt: 58 Byte; 3 Binärsätze als Text dargestellt (Zeilen mit ">").
  > <TRANSF.OK>
  > !*1797525279 0:0.08163881 1:0.010275155 2:0.081608295 3:0.02302508
  > !*1797525339 0:0.068680525 1:0.010305658 2:0.04640782 3:0.03382291 90:6464 91:21.23 92:45.78 93:3.545
```

So liest man den Dateiinhalt:

| Zeile | Bedeutung |
|---|---|
| `!ZEIT K:WERT …` | Eine Messung: Unix-Zeit, dann je Kanal `Nummer:Wert`. Kanäle ab 90 sind Housekeeping-Werte (Batterie, Temperatur, …) |
| `!*ZEIT …` | Dieselbe Zeile, mindestens ein Kanal hat einen Alarm ausgelöst |
| `K:Err2143` | Statt eines Werts: Fehlernummer des Geräts für diesen Kanal |
| `<COOKIE:N>` und `!U Time K:EINHEIT …` | Parametersatz des Geräts und die Einheiten der Kanäle |
| `<TRANSF.OK>`, `<TRANSF.ERR:CODE>` | Ergebnis des vorigen Transfers aus Sicht des Geräts |
| `<RESET>` | Das Gerät wurde neu gestartet |
| Zeilenanfang `\|` | Textzeile, wie sie in der Datei des Geräts steht |
| Zeilenanfang `>` | Vom Gerät binär gespeicherter Datensatz, hier als Text dargestellt |
| Zeilenanfang `?` | Bytes, die keinem Datensatz zuzuordnen sind, als Hex (z. B. wenn ein Ausschnitt mitten in einem Satz beginnt) |

Alle Felder und Formate: [Payloads des Loggers](Payload.md) und
[Binäre Messdaten](Binaere_Messdaten.md).

Die Dateien liegen in `utx_server/user/data/<mac>/` und lassen sich dort auch
direkt lesen oder per SFTP abholen. Der Server löscht sie nicht von selbst
([Wartung](#wartung)).

Ein Gerät sendet bei jedem Transfer nur, was seit dem letzten Mal neu ist.
War es länger nicht erreichbar, schickt es beim automatischen Transfer nur
die neuesten 665 Byte; ältere Daten bleiben im Gerät und lassen sich
[gezielt holen](#datei-vom-gerät-holen).

## Aufträge an ein Gerät

Der Server kann ein Gerät nicht ansprechen. Er hinterlegt einen **Auftrag**,
und das Gerät bekommt ihn als Antwort auf seinen nächsten Transfer. Je Gerät
gibt es einen Auftrag; er steht in der Datei `servercmd.json` im Geräteordner
und wird über **Auftrag an das Gerät** bearbeitet.

```json
{"command": "sys bat|app dir", "remaining": 1, "ack": 0}
```

| Feld | Bedeutung |
|---|---|
| `command` | Kommandos für das Gerät, mit `\|` getrennt. Druckbares ASCII; die Logger-Firmware nimmt höchstens 512 Zeichen, je Kommando 240 |
| `remaining` | Wie oft der Server das Kommando noch sendet. Jede Antwort an das Gerät zählt eins herunter |
| `status` | Vom Server gesetzt: `pending`, solange `remaining` größer 0 ist, sonst `done` |
| `ack` | Fehlt es, bestätigt das Gerät nichts. `0` bis `3`: Das Gerät meldet sofort nach der Ausführung seinen Status und wiederholt diese Meldung bei ausbleibender Antwort so oft |

Dabei gilt:

- **`remaining` zählt Sendeversuche, keine Zustellungen.** Geht eine Antwort
  unterwegs verloren, ist der Versuch verbraucht.
- **Für ein einmaliges Kommando `remaining` auf 1.** Mit `ack` meldet sich das
  Gerät nach der Ausführung gleich wieder; stünde dann noch ein Versuch
  offen, bekäme es dasselbe Kommando erneut und führte es noch einmal aus.
- **Speichern sendet nichts.** Erst der nächste Transfer des Geräts holt den
  Auftrag ab. Zum Abbrechen `remaining` auf 0 setzen.
- Was ein Kommando bewirkt, bestimmt die Firmware des Geräts. Die Ausgabe
  eines Kommandos kommt nicht zum Server zurück; sichtbar wird nur, was das
  Gerät daraufhin sendet, etwa ein Verzeichnis (`app dir`) oder ein
  Dateibereich (`app run …`).

Ob das Gerät den Auftrag erhalten und bearbeitet hat, zeigt sein nächster
Status in den Messdateien: `STATUS … ACKNOWLEDGE` bzw. `NOT_ACKNOWLEDGED`
([Payloads, Ergebnisbits](Payload.md#ergebnisbits-8-und-16-einmal-quittung)).

### Position des Ger?ts abfragen

Ein Logger mit GNSS sucht auf das Kommando `app gnss` hin seine Position und
meldet sie von selbst:

```json
{"command": "app gnss", "remaining": 1, "ack": 0}
```

Die Suche dauert je nach Einstellung des Ger?ts Sekunden bis Minuten; so
lange sendet es nichts. Danach kommt ein eigener Transfer, in den Messdateien
zu erkennen am Status-Teil `"4"`:

```text
Offset 0: Wire "S"
Status-Teil "4":
  LAT: 48.133060?; LNG: -1.636375?
  TTFF: 37 s bis zur ersten Position
```

LAT und LNG sind Breite und L?nge in Grad (Nord und Ost positiv), TTFF die
Zeit bis zur ersten Position. Ohne Empfang steht dort z. B. `Keine Position;
TTFF: -5 = letzter #GNSSFIX-Wert 5 (0x05; zu wenige Satelliten, Berechnung
unm?glich)`. Das Ger?t meldet jedes Ergebnis genau einmal; f?r eine neue
Position braucht es einen neuen Auftrag. Der Server zeigt die Position an und
speichert den Block wie jeden anderen; ausgewertet wird sie erst in einer
[eigenen Auswertung](Eigene_Auswertung.md). Alle Felder:
[Payloads, Teil '4'](Payload.md#teil-4-gnss-position-genau-einmal).

Das Kommando `app run` ohne weitere Angaben l?sst ein Ger?t nur seinen Status
melden, etwa um die Verbindung zu pr?fen.

## Datei an ein Gerät

So kommen eine Parameterdatei oder eine neue Firmware auf das Gerät.

1. Die Datei auf dem Server in den Ordner für Gerätedateien legen: Vorgabe
   `utx_server/data/testdata/`, sonst der in `sw/local.php` als `file_dir`
   eingetragene Ordner. Der Name darf 1 bis 21 ASCII-Zeichen haben, ohne
   Leerzeichen, `/`, `\` und `:`.
2. Unter **Auftrag an das Gerät** eintragen:

   ```json
   {"file": {"name": "iparam.utp", "crc": true, "ack": 2}}
   ```

3. Speichern. Mit dem nächsten Transfer des Geräts beginnt die Übertragung.

| Feld in `file` | Bedeutung |
|---|---|
| `name` | Dateiname im Ordner für Gerätedateien; unter diesem Namen legt das Gerät die Datei an |
| `crc` | Vorgabe `true`: Das Gerät prüft die vollständige Datei mit einer CRC32. **Eingeschaltet lassen** |
| `ack` | `0` bis `3`: Das Gerät bestätigt jeden Block sofort, die Antwort darauf trägt den nächsten. Ohne `ack` kommt je regulärem Transfer des Geräts nur ein Block |
| `block_size` | Optional kleinere Blöcke als die [Blockgröße des Geräts](#blockgrößen-je-gerät) |

Der Server teilt die Datei in Blöcke und führt den Fortschritt im Feld
`transfer` desselben Auftrags (Position, Länge, CRC, Versuche). Ist der letzte
Block bestätigt, steht dort `"status": "done"`.

Ein Kommando im selben Auftrag wird **erst nach** der vollständig bestätigten
Datei gesendet. So lässt sich eine Firmware übertragen und danach einspielen:

```json
{"command": "sys update fw.bin", "remaining": 1, "ack": 0,
 "file": {"name": "fw.bin", "crc": true, "ack": 2}}
```

Die Übertragung endet mit `"status": "failed"` und einem Fehlertext in
`transfer`, wenn

- 16 Sendeversuche ohne bestätigten Fortschritt blieben,
- das Gerät 16 Blöcke verworfen hat (es kann die Datei nicht annehmen, z. B.
  Speicher voll),
- eine Stunde lang keine Anfrage des Geräts kam, oder
- sich die Quelldatei während der Übertragung geändert hat.

Ein wartendes Kommando bleibt dann gesperrt. **Neu beginnen:** das Feld
`transfer` aus dem Auftrag entfernen und speichern. **Abbrechen:** `file` und
`transfer` entfernen. Am Gerät bleibt nach einem Abbruch eine unfertige Datei
liegen, die ein Neuanfang ersetzt.

Verlorene Pakete gleicht das Verfahren selbst aus: Ein Block, den das Gerät
schon hat, wird bestätigt und nicht doppelt geschrieben. Regeln und Format
der Blöcke: [Payloads, g](Payload.md#g--datei-vom-server-zum-gerät).

## Datei vom Gerät holen

Mit einem Kommando sendet das Gerät einen Bereich einer seiner Dateien; er
erscheint als RX-Text unter **Messdateien**.

```json
{"command": "app run data.utd 0 2400", "remaining": 1, "ack": 0}
```

`app run DATEI POS0 MAXBYTES` liefert höchstens einen Block (Vorgabe 2400
Byte) ab Position `POS0`. Der Text nennt Position und Länge; den Rest holt
man mit weiteren Kommandos ab „nächster Offset“. Eine größere Angabe für
`MAXBYTES` kürzt der Server beim Senden auf die Blockgröße des Geräts.
`app dir` liefert das Verzeichnis des Geräts mit Namen, Längen und CRC.

## Blockgrößen je Gerät

Jedes Gerät hat vier Blockgrößen in `stat/device.json`
([Datenablage](Datenablage.md#statdevicejson)), in Datenbytes und aus Sicht
des Geräts:

| Wert | Richtung | Wirkung |
|---|---|---|
| `udp_down`, `tcp_down` | Server → Gerät | Größe eines Dateiblocks, je nach Transport der Anfrage. Zugleich die Grenze jeder Antwort: Blockgröße + 10 % |
| `udp_up`, `tcp_up` | Gerät → Server | `MAXBYTES` in `app run` wird auf den kleineren der beiden gekürzt |

Die Vorgabe 2400 passt zur Logger-Firmware, deren Puffer genau dafür
ausgelegt ist: Kleinere Werte sind möglich, größere scheitern am Gerät. Zum
Ändern die Datei bearbeiten (ganze Zahlen von 1 bis 15000). Ein ungültiger
Wert sperrt das Gerät nicht aus; Aufträge bleiben dann offen und im Gerätelog
steht `servercmd_invalid` oder `device_invalid`.

Hintergrund der Zahl: Das Mobilfunkmodem der Logger reicht eine HTTP-Antwort
nur bis etwa 2720 Byte einschließlich HTTP-Kopf am Stück durch. Auf einem
Webserver mit längeren Kopfzeilen kann `tcp_down` kleiner sein müssen.

## Logs lesen

Jedes angenommene Paket ergibt eine Zeile in der Tagesdatei des Geräts
(`data/var/…/dyn/YYYY-MM-DD.jsonl`, UTC). **Geräte & Logs** verlinkt sie;
aufgeklappt zeigt ein Eintrag alle Felder.

| Eintrag | Bedeutung |
|---|---|
| `enrolled` | Gerät angelegt |
| `SRequest`, `SReply` | Schlüsselaustausch: Gerät fragt, Server antwortet. Unverschlüsselt, ohne Nutzdaten |
| `Data2Server-N` | Datenpaket vom Gerät, N ist sein Paketzähler |
| `Server2Data-N` | Antwortpaket des Servers, N ist dessen eigener Zähler |
| `expired` | Session beendet; `reason` nennt den Grund |
| `user_hook_error` | Die Auswertung (Webhook) war nicht erreichbar oder zu langsam |
| `servercmd_invalid` | Ein Auftrag ist fehlerhaft oder passt nicht in die Antwort |
| `device_invalid` | `stat/device.json` enthält ungültige Blockgrößen |

Die beiden Zähler laufen unabhängig; Lücken sind normal (verlorene Pakete).
Ein `Server2Data`-Eintrag heißt, dass der Server die Antwort erzeugt hat,
nicht, dass sie beim Gerät ankam.

Gründe in `expired`:

| `reason` | Ursache |
|---|---|
| `activation_timeout` | Nach dem Schlüsselaustausch kam 60 s lang kein gültiges Datenpaket |
| `session_timeout` | Eingestellte Höchstdauer (`session_seconds`) erreicht |
| `byte_limit` | 16 MiB mit einem Schlüssel übertragen; das Gerät beginnt eine neue Session |
| `failure_limit` | 16 fehlerhafte Pakete in dieser Session |
| `profile_mismatch` | Gespeicherte Session stammt von einer unverträglichen Serverversion |

**Verworfene Pakete** (eigener Abschnitt auf **Geräte & Logs**) sammelt, was
keinem Gerät zugeordnet oder nicht entschlüsselt werden konnte, mit Absender
und Grund, z. B. `unknown_device`, `missing_session`, `GCM-Tag`,
`repeated_hello`. Ein verworfenes Paket bekommt nie eine Antwort. Auf einem
öffentlichen Server lässt sich dieses Protokoll mit `log_discarded` abschalten
([Installation](Installation.md#4-konfiguration)).

Alle Felder eines Eintrags: [Datenablage](Datenablage.md#paketlog).

## Wartung

- **Paketlogs** rotieren von selbst: je Tag eine Datei, ab 4 MiB eine
  Vorgängerdatei `.1`, nach sieben Tagen gelöscht (`log_bytes`, `log_days`).
- **Interne Daten löschen** unter **Geräte & Logs** entfernt nach Bestätigung
  die Paketlogs, die Session und den Auftrag des angezeigten Geräts.
  **Nach drei unbeantworteten Sendeversuchen mit der alten Session baut das
  Gerät automatisch eine neue Session auf.** Provisionierung mit PSK und
  Blockgrößen sowie die Messdateien bleiben erhalten.
- **Paketlogs löschen** unter **Verworfene Pakete** entfernt nach Bestätigung
  nur die Verwerfungslogs aller Absender.
- **User-Daten löschen** unter **Messdateien** entfernt nach Bestätigung alle
  Messdateien der ausgewählten MAC (RX und TX aller Tage) und den
  UTD-Zwischenstand. Tag und Richtung filtern nur die Anzeige. Provisionierung,
  Session, Auftrag und Paketlogs bleiben erhalten. Messdateien werden nicht
  automatisch gelöscht.
- **Abgelaufene Sessions** räumt der UDP-Listener etwa jede Minute ab. Ohne
  Listener (reiner HTTP-Betrieb) kann `php sw/manage.php gc` regelmäßig über
  Cron bzw. die Aufgabenplanung laufen (unter Linux als Benutzer des
  Webservers); nötig ist das nicht, eine abgelaufene
  Session wird auch beim nächsten Paket des Geräts erkannt.
- **Alle Geräte und Logs löschen** auf **Geräte & Logs** entfernt nach
  Bestätigung sämtliche Geräte mit ihren Schlüsseln, Sessions und Paketlogs.
  Die Messdateien, das Admin-Passwort und die Konfiguration bleiben.

## Sicherung und Wiederherstellung

Zu sichern sind `data/` (Geräte, Schlüssel, Logs), `user/data/`
(Messdateien), `sw/local.php` und eigene Änderungen unter `user/sw/`.
Sicherungen von `data/` enthalten die Schlüssel aller Geräte und sind
entsprechend zu schützen.

**Nach dem Zurückspielen einer Sicherung müssen alle Sessions gelöscht
werden, bevor der Server wieder Pakete annimmt:** die Dateien
`data/var/*/*/*/session/current.json`. Eine alte Session enthält alte
Zählerstände; mit demselben Schlüssel dürfen Zähler nie ein zweites Mal
verwendet werden. Die Geräte bauen danach von selbst neue Sessions auf.
