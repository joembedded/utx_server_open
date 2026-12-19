# Payloads des IoT-Loggers

Diese Datei beschreibt die **regulären Anwendungsdaten zwischen IoT-Gerät und
Server**: Formate, Bedeutung der Felder und Reaktion des Geräts
(Logger-Firmware `jesfs_zephyr`).

Angrenzende Themen stehen jeweils an genau einer anderen Stelle:

| Thema | Datei |
|---|---|
| Transport, Verschlüsselung, Fragmentierung | [UTX_crypto.md](UTX_crypto.md) |
| Test-Payloads `@ A B C` | [UTX_crypto.md, Abschnitt 7](UTX_crypto.md#7-payload-und-testpakete) |
| Eigene Wire-Bytes, eigene Auswertung | [Eigene_Auswertung.md](Eigene_Auswertung.md#eigene-wire-bytes) |
| Aufträge an ein Gerät, Dateiübertragung, Blockgrößen | [Betrieb.md](Betrieb.md#aufträge-an-ein-gerät) |
| Binäre Datensätze in `data.utd` | [Binaere_Messdaten.md](Binaere_Messdaten.md) |

Die Wire-Bytes der Test-Payloads (`@ A B C X`, Antworten `a b c x`) sind
belegt, solange der Testmodus aktiv ist (`testmode_active`, Vorgabe aus). BLE-Kommandos sind nicht
Bestandteil dieser Übersicht.

## Auf einen Blick

| Richtung | Byte | Hex | Bedeutung | Typischer Anlass |
|---|---|---|---|---|
| Gerät → Server | `S` | 0x53 | Status, Mobilfunkdaten, GNSS-Position, Bestätigung | Statusänderung, angeforderte Quittung, `app run` ohne Parameter, `app gnss` |
| Gerät → Server | `F` | 0x46 | Dateibereich vom Gerät | Automatischer Logger oder `app run` |
| Gerät → Server | `D` | 0x44 | Verzeichnis des Geräts | `app dir` |
| Gerät → Server | `G` | 0x47 | Abfrage ohne Daten | Testclients, nicht die Logger-Firmware |
| Server → Gerät | `t` | 0x74 | Serverzeit | Antwort ohne anstehenden Auftrag |
| Server → Gerät | `z` | 0x7A | Shell-Kommandostring | Auftrag für das Gerät, z. B. `app del FILENAME` |
| Server → Gerät | `r` | 0x72 | Quittung anfordern, Wiederholungen einstellen | Zusammen mit einem Auftrag |
| Server → Gerät | `g` | 0x67 | Datei auf das Gerät übertragen | Datei aus dem Server-Dateiverzeichnis |

**Groß-/Kleinschreibung zählt:** Großbuchstaben sind Anfragen des Geräts,
Kleinbuchstaben Antwortteile des Servers. Weitere Antwortteile gibt es nicht.
Eigenständige Payloads `R` und `Z` sind nicht definiert; eine Bestätigung
kommt als `S`.

```mermaid
sequenceDiagram
    participant D as IoT-Gerät
    participant S as PHP-Server
    D->>S: S oder F oder D<br/>auch S + F bzw. S + D
    S-->>D: t oder Auftrag aus z / g, optional r
    Note over D: Daten/Kommandos bearbeiten
    opt Antwort enthielt r
        D->>S: S mit Ergebnisbit 8 oder 16
        S-->>D: t oder nächster Auftrag
    end
```

Das Gerät beginnt jeden Austausch. Der Server sendet nur als Antwort,
höchstens einen Block je vollständiger Anfrage. Alle hier dargestellten
Payloads liegen **innerhalb** eines authentifizierten, verschlüsselten
UTX-Datenblocks. Ein UDP-Block kann mehrere Pakete umfassen; erst nach dem
Zusammensetzen werden seine Felder gelesen. Das erste Byte des Blocks ist das
**Wire-Byte**. `SRequest` und `SReply` sind Handshake-Pakete und haben mit dem
Payload-Byte `S` nichts zu tun.

## So liest man die Formate

`U8`, `U16`, `U32` bedeuten vorzeichenlose Binärzahlen mit 1, 2 bzw. 4 Byte.
`I16` ist eine vorzeichenbehaftete 16-Bit-Zahl. Mehrbytezahlen sind **Big Endian**:
`00 00 01 17` bedeutet 279, `FF B7` als I16 bedeutet −73. `NUL` ist ein
einzelnes Nullbyte. Ein in Anführungszeichen stehender Text sind seine Textbytes.
Die eckigen Klammern der Demo-Pakete sind nur Leseklammern, keine übertragenen Bytes.

Die Geräteblöcke `S`, `F` und `D` haben immer diese Hülle:

```text
┌──────────┬───────────┬──────────────────────────┐
│ S / F / D│ LEN: U32  │ Body: genau LEN Byte     │
│ 1 Byte   │ 4 Byte    │                          │
└──────────┴───────────┴──────────────────────────┘
LEN zählt nur den Body. Gesamtgröße = 5 + LEN.
```

Ein Block lässt sich damit überspringen, ohne seinen Body zu kennen. Ein
Transfer enthält `S` allein, `F` allein, `D` allein, `S + F` oder `S + D`;
`S` steht immer vorn. Der Server verzweigt nur auf das **erste** Byte der
Anfrage. Antwortteile haben jeweils eigene Längenregeln
([Antworten des Servers](#antworten-des-servers)).

## S – Status und Bestätigung

Der Body ist eine Folge von Teilen in Tag-Reihenfolge, jeder mit einem
**ASCII-Tag** und festen Feldern. Die Tags sind z. B. `'0'` = 0x30, nicht das
Binärbyte 0x00. Ein unbekannter Tag beendet die Auswertung, weil seine Länge
nicht bekannt ist.

| Tag | Felder hinter dem Tag | Größe einschließlich Tag | Gesendet, wenn |
|---|---|---:|---|
| `'0'` | STATUS: U8, COOKIE: U32, RUNTIME_SEC: U32, FW: U16, DEVTYPE: U16 | 14 Byte | ein Statusbit ansteht |
| `'1'` | ICCID als Text, danach NUL | bis 24 Byte | ICCID noch nicht quittiert |
| `'2'` | OP_DIGITS: U8, OP_CODE: U32, TAC: U16, CI: U32 | 12 Byte | Zelle/Betreiber noch nicht quittiert |
| `'3'` | RSRP_DBM: I16, RSRQ_DB: I16 | 5 Byte | mindestens ein Wert bekannt |
| `'4'` | LAT: F32, LNG: F32, TTFF: I16 | 11 Byte | Ergebnis einer GNSS-Suche noch nicht quittiert |

`F32` ist eine IEEE-754-Gleitkommazahl mit 4 Byte, Big Endian. Teil `'0'`
steht auch ohne gesetztes Statusbit (STATUS 0), wenn das Gerät mit `app run`
ohne Parameter einen Transfer nur aus `S` sendet.

Der vollständige Body ist höchstens 66 Byte lang. Jede authentifizierte
Antwort quittiert die gesendeten Teile.

| STATUS-Bit | Dezimal | Bedeutung |
|---|---:|---|
| 0x01 | 1 | BOOT: erster Transfer seit Einschalten |
| 0x02 | 2 | NOSESSION: für diesen Transfer war zuerst ein Handshake nötig |
| 0x04 | 4 | ALARM: eine Messung hat einen Alarm erkannt |
| 0x08 | 8 | ACKNOWLEDGE: Antwort mit `r` bzw. erfolgreich verarbeitete `g`-Blöcke bestätigt |
| 0x10 | 16 | NOT_ACKNOWLEDGED: mindestens ein `g`-Block konnte nicht verarbeitet werden |
| 0x20 | 32 | MODEM_REBOOT: das Modem hat seit dem letzten quittierten Status einen Neustart gemeldet |

Mehrere Bits werden addiert: 11 = BOOT + NOSESSION + ACKNOWLEDGE.

| Feld | Interpretation / Demo |
|---|---|
| COOKIE | Kennung der aktiven Parameterdatei (`@COOKIE`); 0 = keine gelesen |
| RUNTIME_SEC | Laufzeit seit Start in Sekunden, z. B. 279 |
| FW | 6 Bits Major, 5 Minor, 5 Patch: 0x0843 = 1.2.3 |
| DEVTYPE | Unter 100 Testgerät, ab 100 Produktion; Beispiel 99 |
| ICCID | SIM-Kennung als Text; führende Nullen erhalten |
| OP_DIGITS / OP_CODE | Anzahl Ziffern / numerische Netzkennung; 5 und 26201 = „26201“ |
| TAC / CI | Tracking Area Code / Cell Identity als Zahlen |
| RSRP_DBM / RSRQ_DB | z. B. −73 dBm / −11 dB; −32768 bedeutet unbekannt |
| LAT / LNG | Breite / Länge in Grad, Nord und Ost positiv; 0, wenn TTFF negativ ist |
| TTFF | ≥ 0: Sekunden bis zur ersten Position. −1…−255: keine Position, minus der letzte `#GNSSFIX`-Wert des Modems. Kleiner: Fehlercode der Firmware (`TB_*`) |

ICCID, Zelle und Signal stammen aus dem vorherigen Modemzyklus und hinken
deshalb einen Transfer hinterher.

### Ergebnisbits 8 und 16: Einmal-Quittung

Die Bits 8 und 16 sind das Ergebnis der **letzten Antwort, die etwas verlangt
hat** (`r` oder `g`). Sie setzt genau eines der beiden und löscht das andere;
bei gleichzeitig 8 und 16 hat **16 Vorrang**.

| Bit | Gesetzt, wenn die Antwort … |
|---|---|
| 8 | `r` enthielt und/oder `g`-Blöcke, und jeder `g`-Block angenommen wurde |
| 16 | einen `g`-Block enthielt, der verworfen wurde |

- Sie werden erst nach Abarbeitung eines laufenden Kommandostrings gemeldet.
- Sie stehen in genau einem Transfer und dessen bytegleichen Wiederholungen
  und verfallen danach, mit oder ohne Antwort.
- Die Quittung enthält **keinen einzelnen Shell-Rückgabecode**; Bit 8 ist kein
  Beweis, dass z. B. eine Datei erfolgreich gelöscht wurde.
- Das Gerät meldet nicht, an welcher Dateiposition es steht.

### Teil '4': GNSS-Position, genau einmal

Nach einer GNSS-Suche (`app gnss` an der Konsole oder als Serverkommando)
meldet das Gerät das Ergebnis in einem Transfer nur aus `S`. LAT und LNG sind
die zuletzt vom Modem gemeldete Position, TTFF die Zeit vom Einschalten des
GNSS bis zur ersten. Ohne Position sind LAT und LNG 0 und TTFF negativ:

| TTFF | Bedeutung |
|---|---|
| −1…−255 | minus der letzte `#GNSSFIX`-Wert, eine Bitmaske: 1 zu wenige Satelliten, 2 zu wenige Ephemeriden, 4 Berechnung unmöglich, 8 DOP zu hoch, 16 SSR zu hoch, 32 Genauigkeit zu gering, 64 Höhe außerhalb, 128 Integritätsprüfung. −5 = zu wenige Satelliten, Berechnung unmöglich |
| −2329 | das Modem hat keine einzige Meldung geliefert |
| anderer Wert ≤ −2000 | GNSS ließ sich nicht starten (Fehlercode der Firmware, z. B. −2326) |

Das Gerät sendet Teil `'4'`, bis **ein** Transfer damit beantwortet wurde,
danach nie wieder: alte Positionen meldet es nicht erneut. Scheitert der
eigene Transfer, steht der Teil im nächsten `S`, z. B. vor dem `F` des
automatischen Loggers.

```text
S [LEN=11]
  '4' [LAT=48.125] [LNG=-1.75] [TTFF=37 s]

Hex: 53 0000000b 34 42408000 bfe00000 0025
```

### Bit 32: Modem-Neustart

Nach MODEM_REBOOT hat das Gerät alles verworfen, was es über das Modem wusste:
ICCID (`'1'`) und Zelle (`'2'`) kommen erneut, sobald sie neu gelesen sind –
meist einen Transfer später –, Signalwerte (`'3'`) erst wieder nach der
nächsten Messung. Das Bit bleibt (wie BOOT und NOSESSION) stehen, bis ein
Status quittiert ist. Die UTX-Session bleibt bestehen; das Bit sagt nichts über
den Grund (Reset durch den Wächter, neues Profil, Neustart des Modems selbst).

**Demo-Payload:** 24 Byte, Quittung plus Signalwerte.

```text
S [LEN=19]
  '0' [STATUS=8] [COOKIE=12345678] [RUNTIME_SEC=279] [FW=0.0.4] [DEVTYPE=99]
  '3' [RSRP=-73 dBm] [RSRQ=-11 dB]

Hex: 53 00000013 30 08 00bc614e 00000117 0004 0063 33 ffb7 fff5
```

```mermaid
sequenceDiagram
    participant D as Gerät
    participant S as Server
    D->>S: S · Status 8, Laufzeit 279 s, Signal -73 / -11
    S-->>D: t · Serverzeit
    Note over D: Gesendete Statusbits quittiert
```

## F – Datei vom Gerät zum Server

```text
F [LEN: U32]
  [NAME: Text + NUL] [FLAGS: U8] [CTIME: U32] [POS0: U32] [DATA: N Byte]
LEN = Länge(NAME ohne NUL) + 10 + N
```

| Feld | Bedeutung |
|---|---|
| NAME | JESFS-Dateiname, bis 21 Zeichen |
| FLAGS | Flags des RAW-Lesedeskriptors, siehe Flag-Tabelle unten; eine vorhandene Datei trägt immer READ + RAW (9) |
| CTIME | Erstellungszeit; Unixsekunden oder Laufzeitwert |
| POS0 | Dateiposition des ersten mitgeschickten Bytes, beginnend bei 0 |
| DATA | Unveränderte Dateibytes; Anzahl aus LEN ableiten, höchstens 2400 |

`F` enthält **keine Gesamtdateilänge und keine eigene CRC**. `N=0` ist erlaubt:
Datei leer, kein neues Byte, MAXBYTES=0 oder Position am/hinter dem Dateiende.
Eine Position hinter dem Ende wird auf das tatsächliche Ende begrenzt.
Eine fehlende Datei hat exakt `FLAGS=0, CTIME=4294967295, POS0=0, DATA leer`.
Ein größeres MAXBYTES als 2400 wird gekürzt; den Rest holt der Server mit
weiteren Kommandos ab `POS0 + N`.

**Demo:** `app run hello.txt 0 5` liefert die ersten fünf Bytes.

```text
F [LEN=24] [NAME="hello.txt" + NUL] [FLAGS=9: READ+RAW]
  [CTIME=1700000000] [POS0=0] [DATA="Hello"]
Nächste Dateiposition: 5. Gesamtgröße dieser Payload: 29 Byte.
```

```mermaid
sequenceDiagram
    participant D as Gerät
    participant S as Server
    D->>S: Regulärer Status / Loggertransfer
    S-->>D: z · app run hello.txt 0 5
    Note over D: Dateibereich lesen
    D->>S: F · hello.txt, Position 0, Inhalt Hello<br/>ggf. S davor
    S-->>D: t · Serverzeit
```

Der automatische Logger sendet auf demselben Weg die neuen Bytes von
`data.utd`, höchstens 665 je Transfer, damit ein UDP-Paket reicht. Ein
F-Bereich kann mitten in einem Datensatz beginnen oder enden. Den Inhalt von
`data.utd` beschreibt der Abschnitt
[Dateiinhalt von data.utd](#dateiinhalt-von-datautd); andere Dateien können
beliebige Binärdaten enthalten, deren inneres Format `F` nicht festlegt.

## D – Verzeichnis vom Gerät zum Server

```text
D [LEN: U32]
  [DISK_SIZE: U32] [DISK_AVAIL: U32] [FORMAT_TIME: U32]
  je Datei: [NAME + NUL] [FLAGS: U8] [LEN_FILE: U32] [CTIME: U32] [CRC32: U32]
```

Alle Größen sind Bytezahlen. Die ersten 12 Body-Bytes beschreiben das Medium.
Danach folgen ohne gesonderten Zähler alle aktiven Dateien bis zum Body-Ende;
gelöschte fehlen. Ein Eintrag benötigt `Länge(NAME) + 14` Byte. Eine leere
Liste hat LEN=12. Die Länge einer noch offenen Datei wird durch Lesen
ermittelt; 4294967295 steht bei fehlgeschlagener Ermittlung für „unbekannt“.
`CRC32` ist 4294967295 bei einer Datei ohne CRC.

**Demo:** ein Medium mit einer Datei.

```text
D [LEN=35] [DISK_SIZE=1048576] [DISK_AVAIL=900000] [FORMAT_TIME=1700000000]
  [NAME="hello.txt" + NUL] [FLAGS=16: CRC] [LEN_FILE=16]
  [CTIME=1700000000] [CRC32=4051693335 = 0xF17FEF17]
```

```mermaid
sequenceDiagram
    participant D as Gerät
    participant S as Server
    D->>S: Regulärer Transfer
    S-->>D: z · app dir
    D->>S: D · Speichergrößen und Dateiliste<br/>ggf. S davor
    S-->>D: t · Serverzeit
```

### Gemeinsame Dateiflags und Zeitwerte

| Bit | Name | Bedeutung |
|---|---|---|
| 0x01 | READ | Zum Lesen geöffnet |
| 0x02 | CREATE | Anlegen |
| 0x04 | WRITE | Schreiben |
| 0x08 | RAW | RAW-Lesen/-Zugriff |
| 0x10 | CRC | Datei mit CRC |
| 0x20 | UNCLOSED | Noch nicht abgeschlossen |
| 0x40 | EXT_SYNC | Externe Synchronisation |
| 0x80 | RES | Reserviert |

`F` überträgt Deskriptorflags, `D` Dateisystemflags plus UNCLOSED.
`g` wertet nur CRC und EXT_SYNC aus. Beispiel 41 = READ + RAW + UNCLOSED.
Zeitwerte ab 1000000000 sind plausible Unixsekunden; kleinere Werte werden
als Laufzeitwerte dargestellt. 4294967295 kennzeichnet nicht gesetzte Werte.
1700000000 entspricht 2023-11-14 22:13:20 UTC.

## G – Abfrage ohne Daten

```text
G        1 Byte, keine Länge, kein Body
```

`G` holt die Antwort ab, die auch `S`, `F` und `D` bekämen: den anstehenden
Auftrag, sonst die Serverzeit. Bytes hinter `G` werden nicht ausgewertet.
`G` trägt keinen Status und kann deshalb keinen `g`-Block quittieren; ein
offener Block kommt unverändert noch einmal. Testclients
verwenden `G`. Die Logger-Firmware sendet es nicht.

## Antworten des Servers

Die Antwort ist eine Folge von Teilen. Jeder Teil ist optional, das Gerät
nimmt sie in beliebiger Reihenfolge und Kombination an.

| Teil | Aufbau | Größe |
|---|---|---:|
| `t` | UNIX_TIME: U32 | 5 Byte |
| `z` | TEXT_LEN: U16, TEXT | 3 + TEXT_LEN |
| `r` | REPEATS: U8 | 2 Byte |
| `g` | LEN: U32, Body | 5 + LEN |

- **Jede authentifizierte Antwort zählt als Antwort**, gleich was sie enthält.
  Bleibt sie aus, gilt der Transfer am Gerät als gescheitert.
- Ein unbekanntes Antwortbyte oder ein zu kurzer Teil beendet die Auswertung;
  bereits davor verarbeitete Teile bleiben wirksam.
- Die ganze Antwort darf den Empfangspuffer des Geräts nicht überschreiten:
  **2640 Byte Klartext** (ein Dateiblock von 2400 Byte plus 10 %). Eine
  längere Antwort lässt den Transfer scheitern, nichts davon wird ausgewertet.

Der mitgelieferte Server sendet genau eine dieser Antworten:

1. offener Dateiauftrag: `g`, optional gefolgt von `r`
2. sonst Kommando mit `remaining > 0`: `z`, optional gefolgt von `r`
3. sonst: `t`

`t` steht dort also nie neben einem Auftrag.

## t – Serverzeit als Antwort

```text
t [UNIX_TIME: U32]     Gesamt: 5 Byte
Demo: t [1700000000] = 74 65 53 f1 00
```

Das Gerät übernimmt plausible Serverzeit ab 1000000000, wenn seine Uhr um
mehr als 15 Sekunden abweicht.

```mermaid
sequenceDiagram
    participant D as Gerät
    participant S as Server
    D->>S: S / F / D
    S-->>D: t · 1700000000
    Note over D: Bei Bedarf Geräteuhr stellen
```

## z – Serverkommandos, einschließlich app del

```text
z [TEXT_LEN: U16] [TEXT: genau TEXT_LEN ASCII-Bytes, ohne NUL]
```

Die Firmware akzeptiert höchstens **512 Byte druckbares ASCII (0x20–0x7E)**,
je Kommando höchstens 240 Byte; sonst verwirft sie den ganzen String.
`|` trennt Kommandos. Umgebende Leerzeichen werden entfernt, leere Einträge
übersprungen. Der Server überträgt den Text unverändert; das Gerät führt die
Kommandos nacheinander wie Konsolenzeilen aus. Ein fehlgeschlagenes Kommando
hält die folgenden nicht auf. Zur Verfügung stehen alle Kommandos der
Gerätekonsole.

| Kommandotext | Zweck | Ergebnis im Protokoll |
|---|---|---|
| `app run FILENAME POS0 MAXBYTES` | Dateibereich zum Server schicken | Neuer Geräte-Transfer `F`, ggf. mit `S` |
| `app dir` | Verzeichnis zum Server schicken | Neuer Geräte-Transfer `D`, ggf. mit `S` |
| `app run` (ohne Parameter) | Status melden, ohne Daten | Neuer Geräte-Transfer nur aus `S`, Teil `'0'` immer dabei |
| `app gnss` | GNSS-Position suchen und melden | Nach der Suche (Sekunden bis Minuten, solange keine Transfers) ein Transfer nur aus `S` mit Teil `'4'` |
| `app del FILENAME` | Benannte Datei auf dem Gerät löschen | Mit `r` anschließend Statusquittung; mit `app dir` Ergebnis kontrollieren |

`app del FILENAME` löscht geschlossene und ungeschlossene Dateien. Eine
fehlende Datei ist am Gerät ein Fehler (`TB_FS_FILE_NOT_FOUND`), der nur auf
dessen Konsole erscheint. Zur Kontrolle `app dir` anhängen:
`app del demo.txt|app dir`.

Ein Kommando, das einen Transfer startet, wird abgewartet, bevor das nächste
läuft. Solange ein String in Arbeit ist, ignoriert das Gerät einen weiteren.

**Demo:** `app del demo.txt` hat 16 Byte Text. Zusammen mit `r=2`:

```text
z [TEXT_LEN=16] [TEXT="app del demo.txt"]  r [REPEATS=2]
7a 00 10 61 70 70 20 64 65 6c 20 64 65 6d 6f 2e 74 78 74 72 02
Gesamtgröße: 21 Byte.
```

```mermaid
sequenceDiagram
    participant D as Gerät mit app del
    participant S as Server
    D->>S: S / F / D
    S-->>D: z · app del demo.txt + r · 2
    Note over D: Kommando abarbeiten
    D->>S: S · Ergebnisbit 8 (kein Shell-Rückgabecode)
    S-->>D: z · app dir
    D->>S: D · aktuelle Dateiliste
    S-->>D: t
    Note over S: Prüfen, ob demo.txt fehlt
```

## r – Bestätigung anfordern

```text
r [REPEATS: U8, 0 bis 3]     Gesamt: 2 Byte
Demo: 72 02 = r, zwei Wiederholungen (nicht ASCII "2").
```

`r=0` bedeutet **einen Erstversuch ohne Wiederholung**. `r=2` bedeutet einen
Erstversuch und höchstens zwei Wiederholungen bei ausbleibender Antwort.
Größere Werte als 3 verweigert die Firmware. Der eingestellte Wert gilt weiter,
auch für andere Transfers, bis ein neues `r` ihn ändert.

Nach laufenden Kommandos sendet das Gerät einen Status-Transfer: `S` allein
mit seinem Ergebnisbit. Ohne `g` setzt `r` Bit 8; mit `g` entscheidet dessen
Verarbeitung über Bit 8 oder 16
([Einmal-Quittung](#ergebnisbits-8-und-16-einmal-quittung)).
Wiederholungen verwenden denselben Inhalt Byte für Byte (auch RUNTIME_SEC),
aber **neue UTX-Counter**; sie sind also kein Replay. Die Antwort auf den
Status-Transfer darf wieder `z`, `g` und `r` enthalten; so lassen sich
Kommandos und Dateiblöcke nacheinander schicken und einzeln quittieren.

```mermaid
sequenceDiagram
    participant D as Gerät
    participant S as Server
    D->>S: Regulärer Transfer
    S-->>D: z · sys bat + r · 2
    Note over D: Kommandobearbeitung abschließen
    D->>S: S · Quittung, Erstversuch
    S--xD: Antwort verloren
    D->>S: S · gleiche Quittung, neuer Counter
    S-->>D: t
    Note over D: Keine weitere Wiederholung
```

Wann ein Server `r` senden soll, steht in der
[Betriebsanleitung](Betrieb.md#aufträge-an-ein-gerät).

## g – Datei vom Server zum Gerät

Mit `g` überträgt der Server eine Datei in das Dateisystem (JESFS) des Geräts,
zum Beispiel ein Firmware-Image. Die Datei wird in Blöcke geteilt; jede
Antwort trägt in der Regel einen Block.

```text
g [LEN: U32]
  [NAME + NUL] [FLAGS: U8] [POS0: U32] [FILE_LEN: U32] [CRC32: U32] [DATA: N Byte]
LEN = Länge(NAME ohne NUL) + 14 + N
Gesamtgröße = Länge(NAME) + 19 + N
```

| Feld | Bedeutung |
|---|---|
| NAME | 1–21 druckbare ASCII-Zeichen (0x21–0x7E, kein Leerzeichen); der Server erlaubt keine Pfade |
| FLAGS | Dateiflags; es zählen nur CRC (0x10) und EXT_SYNC (0x40) |
| POS0 | Position des ersten Datenbytes in der Datei |
| FILE_LEN | **Gesamtdateilänge** |
| CRC32 | CRC der ganzen Datei oder 4294967295 (0xFFFFFFFF) = keine |
| DATA | N Bytes, höchstens 2400; leere Blöcke sind möglich |

Es gilt `POS0 + N ≤ FILE_LEN`. NAME, FLAGS, FILE_LEN und CRC32 bleiben für
alle Blöcke derselben Datei gleich.

Die CRC ist das **Komplement des Standard-CRC32** (ISO 3309):
`(~crc32($datei)) & 0xFFFFFFFF` in PHP. Für die leere Datei ist das
0xFFFFFFFF, derselbe Wert wie „keine CRC“. Ein gesetztes CRC-Flag kann
trotzdem eine geräteseitige CRC-Berechnung auslösen.

### Was das Gerät mit einem Block tut

Das Gerät verarbeitet jeden Block sofort und für sich allein. **Ein Block wird
angenommen, wenn er mit der Datei übereinstimmt und sie höchstens
verlängert.** Was er mit der Datei gemeinsam hat, vergleicht das Gerät mit
seinem Speicher; was über das Dateiende hinausreicht, hängt es an.

| Fall | Wirkung |
|---|---|
| `POS0 = 0` | Datei mit ihren Flags **neu anlegen** (eine vorhandene gleichen Namens wird ersetzt) und DATA schreiben. Ausnahme: Die Datei beginnt schon mit genau diesem Block; dann wird nichts geschrieben |
| `0 < POS0 ≤` Ende der Datei | Gemeinsame Bytes vergleichen, den Rest anhängen. Liegt der Block ganz in der Datei, wird nichts geschrieben |
| Ende der Datei `= FILE_LEN` | Datei **schließen**. Mit CRC-Flag oder CRC32 ≠ 0xFFFFFFFF liest das Gerät sie vorher zurück und rechnet die CRC selbst. Weicht sie ab, **löscht** es die Datei |
| Datei ist schon geschlossen | Gleiche Länge und CRC (ohne CRC: gleicher Inhalt): schon vollständig, als angenommen bestätigt. Sonst wie „Datei fehlt“ |
| `POS0 >` Ende, Datei fehlt | Block **verwerfen**, nichts schreiben. Ausnahme nach einem Geräte-Reset: Endete der schon geschriebene Teil mit 0xFF-Bytes, nimmt das Gerät einen Block mit CRC32 auch knapp hinter dem erkannten Ende an. Dateien deshalb immer mit CRC senden |
| Anderer Inhalt | Block **verwerfen**; danach nimmt das Gerät für diese Datei nur noch `POS0 = 0` an |

- Ein Block, den das Gerät schon hat, wird **bestätigt**, nicht verworfen.
- `POS0 = 0` mit `N = FILE_LEN` legt die Datei in einem Schritt an und
  schließt sie. `FILE_LEN = 0` erzeugt eine leere Datei.
- Ein Block **ohne Daten** mit `POS0 > 0` ist eine Positionsprobe: Er gelingt
  genau dann, wenn POS0 das aktuelle Ende der Datei ist, und ändert nichts.
- Weitere Gründe, einen Block zu verwerfen: unbrauchbarer Kopf (Name,
  `POS0 + N > FILE_LEN`), Dateisystem voll oder am Gerät gerade belegt.

Das Ergebnis steht in den Bits 8 und 16 des nächsten `S`
([Einmal-Quittung](#ergebnisbits-8-und-16-einmal-quittung)): mit `r` in
derselben Antwort sofort als Status-Transfer, ohne `r` mit dem nächsten
regulären Transfer.

**Demo:** `hello.txt` mit `Hello UTX file!\n`, 16 Byte, CRC 0xF17FEF17.
Diese Bytes hat das Gerät so angenommen und die Datei geschlossen.

```text
Block 1: g [LEN=33] [NAME="hello.txt"] [FLAGS=16] [POS0=0]
           [FILE_LEN=16] [CRC32=4051693335] [DATA="Hello UTX "]  r [0]
Block 2: g [LEN=29] [NAME="hello.txt"] [FLAGS=16] [POS0=10]
           [FILE_LEN=16] [CRC32=4051693335] [DATA="file!\n"]      r [0]
NAME hat auf dem Wire jeweils einen NUL-Abschluss.

Hex ohne r:
67 00000021 68656c6c6f2e747874 00 10 00000000 00000010 f17fef17 48656c6c6f2055545820
67 0000001d 68656c6c6f2e747874 00 10 0000000a 00000010 f17fef17 66696c65210a
```

```mermaid
sequenceDiagram
    participant D as Gerät
    participant S as Server
    D->>S: Regulärer Transfer
    S-->>D: g · Offset 0, 10 Byte + r · 0
    D->>S: S · Bit 8, erster Block geschrieben
    S-->>D: g · Offset 10, 6 Byte + r · 0
    Note over D: CRC prüfen und Datei schließen
    D->>S: S · Bit 8 (oder 16 bei Fehler)
    S-->>D: t oder nächster Auftrag
```

Wie ein Server daraus eine Übertragung mit Wiederholungen macht, steht unter
[Datei an ein Gerät](Betrieb.md#datei-an-ein-gerät).

## Grenzen der Firmware

| Grenze | Wert |
|---|---|
| `S`-Body | 66 Byte |
| Dateiname | 21 Zeichen |
| DATA in `F` und `g` | 2400 Byte |
| DATA in `F` beim automatischen Transfer | 665 Byte |
| Ganze Antwort des Servers | 2640 Byte |
| TEXT in `z` | 512 Byte, je Kommando 240 |
| REPEATS in `r` | 0 bis 3 |

Der Server führt die Blockgrößen je Gerät und hält sie selbst ein:
[Blockgrößen je Gerät](Betrieb.md#blockgrößen-je-gerät).

## Dateiinhalt von data.utd

`F` legt den Inhalt einer Datei nicht fest. Die Logdatei `data.utd` besteht
aus Textzeilen und, je nach Einstellung des Geräts, aus binären Datensätzen.
Beide Formen dürfen sich in einer Datei abwechseln.

**Textformat** (`sysconf` Bit 8 aus): jede Zeile endet mit `\n` (0x0A). `K`
ist die Kanalnummer, Housekeeping-Werte haben die Kanäle ab 90.

```text
<RESET>                        erster Datensatz nach einem Reset
<TRANSF.OK>                    Ergebnis des letzten Transfers,
<TRANSF.ERR:CODE>              bzw. dessen Fehlercode
<COOKIE:N>                     Parametersatz, danach die Einheitenzeile
!U Time K:EINHEIT K:EINHEIT …
!ZEIT K:WERT K:WERT …          Messwerte; K:ErrN statt eines Werts bei Fehler
!*ZEIT K:WERT K:WERT …         dieselbe Zeile mit Alarm
```

**Binärformat** (`sysconf` Bit 8 an, Vorgabe der Firmware): Die Zeilen
`!ZEIT …` und `<TRANSF…>` sind durch Sätze ersetzt, die mit 0xFE und einem
Code beginnen; `<RESET>`, `<COOKIE:N>` und `!U Time …` bleiben Text. Codes,
Zahlenformat (`float32`/`float16`), Fehlercodes und Referenzvektoren stehen
ausschließlich in
[Binaere_Messdaten.md](Binaere_Messdaten.md).

Für beide Formen gilt:

- Die Hülle von `F` bleibt. Datensätze sind DATA; LEN, POS0 und die
  Fragmentierung ändern sich nicht.
- DATA ist ein Ausschnitt der Datei ab POS0. Er kann mitten in einem
  Datensatz beginnen und enden, auch zwischen den beiden Bytes eines Codes.
- Nach einem gescheiterten Transfer sendet das Gerät ab derselben Position
  erneut. Über POS0 lässt sich die Überlappung erkennen.
- Die Decodierung gehört in die User-Software, nicht in den UTX-Kern:
  `user/sw/UtdDecode.php`. Die Logdarstellung (`PayloadText.php`) zeigt
  Binärsätze von `*.utd`-Dateien als die Textzeile, die das Textformat
  geschrieben hätte, und setzt einen Satz fort, der über zwei
  aufeinanderfolgende Blöcke geht.
