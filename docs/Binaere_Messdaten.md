# Binäre Messdaten in `data.utd`

**Format 1.0**

Ein Logger schreibt seine Messwerte in die Datei `data.utd` und sendet neue
Teile davon an den Server
([Payloads des Loggers](Payload.md#f--datei-vom-gerät-zum-server)). Die Messwerte
stehen dort als Textzeilen oder als kompakte binäre Datensätze. Dieses Dokument
beschreibt das binäre Format vollständig: Codes, Zahlenformat, Fehlercodes,
Regeln für einen Decoder und Referenzvektoren. Der Server zeigt die Datensätze
im Klartext ([Betrieb](Betrieb.md#messdateien)); wer selbst decodieren will,
findet hier alles Nötige. Das Textformat steht in
[Payload.md](Payload.md#dateiinhalt-von-datautd).

Eine vollständige, etwa per BLE heruntergeladene `.utd`-Datei lässt sich mit
dem [UTX-Dateidecoder im Playground](../playground/readme.md) lokal im Browser
lesen. Er zeigt Text- und Binärsätze gemeinsam an und formatiert die
UTX-Zeit nach ISO 8601, etwa `2026-12-17T16:58:13Z` (UTC). Der Klartext
zeigt den Alarmstatus als `Alarm=1` oder `Alarm=0`. Im CSV-Export hat
der Status eine eigene Spalte. Die folgenden Formatangaben und
Referenzvektoren beschreiben weiterhin das Loggerformat.

## 1. Überblick

Der Logger schreibt je Messung (Action) einen Datensatz an `data.utd` an. Im
Textformat ist das eine Zeile wie

```text
!*1797522648 0:0 1:0 2:0.04 3:0.05 90:6492 91:20.8 92:45.9 93:1.6764
```

Im **Binärformat** steht an ihrer Stelle ein Satz aus `float32`- oder
`float16`-Werten, und das Ergebnis eines Transfers ist ein Code aus zwei bis
sechs Bytes statt `<TRANSF.OK>`. Dieselbe Messung mit vier Kanälen und vier
HK-Werten belegt 32 statt rund 70 Byte, mit `float16`-Kanälen 24 Byte.

- **Schalter:** Bit 8 von `sysconf` (Wert 256). Vorgabe **an** (`sysconf` =
  400). Ohne das Bit ist die Datei bytegleich zum bisherigen Textformat.
- **Breite je Kanal:** Bit 3 von `#N.action` (Wert 8) wählt `float16`, sonst
  `float32`. HK-Werte (Kanäle 90–99) sind immer `float16`.
- **Text bleiben** `<RESET>`, `<COOKIE:N>` und die Einheitenzeile `!U Time …`.
- Die Datei darf das Format beliebig oft wechseln. Jeder Satz ist für sich
  decodierbar und braucht kein Endezeichen.
- Der Transport ändert sich nicht: `F`-Blöcke tragen die Dateibytes
  unverändert, Positionen zählen gespeicherte Bytes.

## 2. Codes und Escaping

Alle Zahlen in Tabellen sind hexadezimal. Das Byte `FE` (ESC) leitet immer ein
Paar ein; das zweite Byte ist der Code. `FE 12` ist also ESC 18 dezimal.

| Bytes | ESC dez. | Bedeutung | Daten nach dem Paar |
|---|---:|---|---|
| `FE 00` | 0 | Nutzbyte `FE` | – (nur innerhalb eines Satzes) |
| `FE 01` | 1 | Nutzbyte `FF` | – (nur innerhalb eines Satzes) |
| `FE 02` / `FE 12` | 2 / 18 | Messsatz mit Zeit | Zeit, Kanalblöcke, HK |
| `FE 03` | 3 | BREAK: offenen Satz verwerfen | keine |
| `FE 04` / `FE 14` | 4 / 20 | Messsatz mit Zeit, Alarm | Zeit, Kanalblöcke, HK |
| `FE 05` / `FE 15` | 5 / 21 | Messsatz ohne Zeit | Kanalblöcke, HK |
| `FE 06` / `FE 16` | 6 / 22 | Messsatz ohne Zeit, Alarm | Kanalblöcke, HK |
| `FE 07` | 7 | **Transfer OK** | keine |
| `FE 08` | 8 | **Transfer ERROR** | Ergebnis als I16, Big Endian |
| alle übrigen | | reserviert | – |

Die jeweils zweite Variante der Messsätze (Code + `10`) kündigt eine zweite
HK-Maske an ([Abschnitt 3.3](#33-housekeeping)). `FE 13` und `FE 17` sind keine
gültigen Codes, `FE FE` ist kein Paar.

**Escaping.** Das Startpaar steht unverändert in der Datei. Jedes Byte danach,
das zum Satz gehört (Zeit, Steuerbytes, Werte, Masken, Fehlercodes,
Transferergebnis), wird genau einmal maskiert: `FE` → `FE 00`, `FF` → `FE 01`.
Daraus folgt:

- `FF` kommt in der Datei nie vor. Das Ende einer ungeschlossenen JESFS-Datei
  (leerer Flash = `FF`) bleibt eindeutig.
- `FE` gefolgt von einem Code größer 1 ist **immer** ein Satzanfang, BREAK
  oder Transfercode, nie ein Wert. Ein Decoder findet damit auch mitten in
  der Datei den nächsten Anfang.
- In gültigem UTF-8 kommen `FE` und `FF` nicht vor. Textzeilen brauchen keine
  Maskierung.
- Im Satz sind `00`, `0A` und `0D` gewöhnliche Nutzbytes. Es gibt kein
  Zeilenende, kein NUL, kein Base64 und kein HEX.

Alle Mehrbyte-Werte sind Big Endian. Längenangaben in diesem Dokument zählen
Nutzbytes; in der Datei kommen die Escape-Bytes hinzu.

## 3. Messsatz

```text
FE Code
  escape( [ZEIT: U32]
          { 00 KANAL | ANZAHL { F32 } | 40+ANZAHL { F16 } }
          80+MASKE1 { F16 }
          [ 80+MASKE2 { F16 } ] )
```

### 3.1 Zeit

Bei den Codes `02`, `04`, `12`, `14` folgen vier Zeitbytes: Unix-Sekunden,
vorzeichenlos. Nach dem Escaping sind das vier bis acht Dateibytes.

Bei `05`, `06`, `15`, `16` fehlt die Zeit. Ein Decoder liefert dann „keine
Zeit“. Er setzt weder 0 noch die vorige Zeit noch den Empfangszeitpunkt ein;
eine übertragene Zeit 0 bleibt davon unterscheidbar. **Der Logger schreibt
immer mit Zeit.** Die zeitlosen Codes sind im Encoder vorhanden und für
Messungen ohne gültige Uhr vorgesehen.

### 3.2 Kanalblöcke

Der Decoder führt einen Kanalzeiger, der bei 0 beginnt. Ein Steuerbyte
bestimmt, was folgt:

| Steuerbyte | Bedeutung |
|---|---|
| `00 kk` | Zeiger auf Kanal `kk` setzen (0 ≤ `kk` ≤ 89, nie rückwärts) |
| `01`…`3F` | 1–63 Kanäle ab dem Zeiger als F32, je vier Bytes |
| `41`…`7F` | 1–63 Kanäle ab dem Zeiger als F16, je zwei Bytes |
| `40` | reserviert, ungültig |
| `80`…`FF` | erste HK-Maske: Ende der Kanalblöcke |

Regeln für den Encoder:

- Nur Kanäle mit `IPARAM_ACTION_RECORD` im Bereich 0 … `first_free_channel` − 1
  werden geschrieben. Lücken sind zulässig.
- Vor einem Kanal, der nicht am Zeiger liegt, steht `00 kk`, auch wenn schon
  Kanal 0 fehlt.
- Benachbarte Kanäle gleicher Breite bilden einen Block. Ein Wechsel der
  Breite beginnt einen neuen Block **ohne** Sprung; nach 63 Werten ebenso.
- Ein Fehler belegt genau einen Wert der Breite seines Kanals
  ([Abschnitt 6.2](#62-fehlercodes)).
- Messkanäle haben die Nummern 0–89; `IPARAM_CHANS <= 90` ist zur Buildzeit
  abgesichert.

### 3.3 Housekeeping

Die **erste Maske steht immer**, auch ohne HK-Werte (dann `80`). Sie beendet
die Kanalblöcke.

| Maske | Byte | Bit 0 … Bit 6 |
|---|---|---|
| 1 | `80` + Bits | HK 90, 91, 92, 93, 94, 95, 96 |
| 2 | `81`…`87` | HK 97, 98, 99 (Bits 0–2) |

Auf jede Maske folgt je gesetztem Bit ein F16-Wert, in aufsteigender
Bitfolge. Die zweite Maske steht genau dann, wenn der Startcode sie mit `10`
ankündigt, also wenn einer von HK 97–99 fällig ist; sie ist dann nie leer.
Sind nur HK 97–99 fällig, lautet die erste Maske `80`. Die Masken `FE` und
`FF` werden wie jedes Nutzbyte maskiert.

Fällig sind die HK-Werte aus `hkflags`, wenn die Action sie gemessen hat
(HK-Periode abgelaufen oder Transfer folgt), sonst keiner.

### 3.4 Satzende

Der Satz hat kein Endezeichen. Sein Ende ergibt sich aus dem Inhalt:

```text
Startpaar lesen, Kanalzeiger = 0
Bei Code mit Zeit: 4 Nutzbytes Zeit
Steuerbytes verarbeiten, bis eines Bit 7 gesetzt hat      -> das ist Maske 1
2 x (Anzahl gesetzter Bits in Maske 1) Nutzbytes lesen
Bei Code mit 10: Maske 2 lesen (81..87), 2 x Bitanzahl Nutzbytes lesen
Satz ist vollständig; das nächste Dateibyte gehört nicht mehr dazu
```

Nur an einer Steuerbyte-Position bedeutet Bit 7 „HK-Maske“. In Zeit und Werten
sind alle Bitmuster möglich.

Ein Satz nur aus Zeit (kein aufzeichnender Kanal, HK nicht fällig) ist
`FE 02`, vier Zeitbytes, `80`. Gibt es weder Kanäle noch HK-Flags, meldet die
Messung wie bisher `TB_MEASURE_NOCHANNELS` und der Logger schreibt nichts.

## 4. Transfercodes

Das Ergebnis des zuletzt abgeschlossenen Transfers steht einmal am Anfang des
nächsten Datensatzes. Im Textformat ist das `<TRANSF.OK>` bzw.
`<TRANSF.ERR:CODE>` mit Zeilenende, im Binärformat:

| Bytes | Bedeutung | Entspricht im Text |
|---|---|---|
| `FE 07` | Transfer OK | `<TRANSF.OK>` |
| `FE 08 hh ll` | Transfer ERROR, Ergebnis `hhll` als I16 | `<TRANSF.ERR:CODE>` |

Das Ergebnis ist der Rückgabewert des Workers, unverändert und mit Vorzeichen
(TB-Fehlernummer, z. B. −2053 `TB_NETWORK_TIMEOUT` = `F7 FB`). Beide Bytes
werden maskiert: −2 ist `FE 08 FE 01 FE 00`. Der Code ist nach zwei bzw. vier
bis sechs Dateibytes vollständig; danach folgt Text oder der nächste Code.

## 5. BREAK und Wiederanlauf

`FE 03` verwirft einen Satz, der noch offen ist. Außerhalb eines Satzes hat es
keine Wirkung.

Nötig ist das, wenn hinter einem möglicherweise abgebrochenen Satz **Text**
folgt: dessen erste Bytes sähen sonst wie fehlende Werte aus. Vor einem neuen
Startpaar oder Transfercode ist kein BREAK nötig, denn jeder Code größer 1
beendet einen offenen Satz von selbst.

Der Logger schreibt BREAK deshalb in genau zwei Fällen, jeweils als erste
Bytes des Datensatzes:

1. **Binärformat und `<RESET>`**: Ob der letzte Schreibvorgang vor dem Reset
   vollständig war, ist nicht bekannt.
2. **Nach einem gescheiterten Schreibvorgang** eines Datensatzes mit binärem
   Teil, unabhängig vom Format des folgenden Datensatzes.

Im reinen Textbetrieb (Bit 8 aus, kein Schreibfehler eines Binärsatzes) steht
nie ein BREAK in der Datei.

Reihenfolge innerhalb eines Datensatzes des Loggers:

```text
[FE 03]  [<RESET>\n]  [FE 07 | FE 08 hh ll]  [<COOKIE:N>\n!U Time ...\n]  Messsatz
```

**Grenze des Verfahrens.** Die Längenregeln erkennen abgeschnittene Sätze. Eine
Prüfsumme gegen verfälschte Bytes innerhalb eines Satzes gibt es nicht; die
schützt der Transport (UTX) und bei geschlossenen Dateien die JESFS-CRC.

## 6. Zahlenformat

### 6.1 IEEE 754 und das reservierte Fehlerband

Werte sind IEEE 754 `binary32` (F32) oder `binary16` (F16). Für Fehler ist in
beiden Breiten die **betragsgrößte negative reguläre Exponentengruppe**
reserviert; die Fehlernummer steht in der Mantisse.

| Eigenschaft | F32 | F16 |
|---|---|---|
| Aufteilung Vorzeichen / Exponent / Mantisse | 1 / 8 / 23 Bit | 1 / 5 / 10 Bit |
| Fehlerband (Rohbits) | `FF000000` … `FF7FFFFF` | `F800` … `FBFF` |
| Fehler erkennen | `(bits & FF800000) == FF000000` | `(bits & FC00) == F800` |
| Code auslesen | `bits & 007FFFFF` | `bits & 03FF` |
| Zahlenwert des Bands | −1,70·10³⁸ … −3,40·10³⁸ | −32768 … −65504 |
| Kleinster gültiger Messwert | `FEFFFFFF` ≈ −1,7014117·10³⁸ | `F7FF` = −32752 |
| Größter gültiger Messwert | `7F7FFFFF` ≈ 3,4028235·10³⁸ | `7BFF` = 65504 |
| −Inf (kein Fehler) | `FF800000` | `FC00` |

Als Zahl gelesen ist ein F16-Fehlercode `c` der Wert −(32768 + 32·c), ein
F32-Fehlercode −(2¹²⁷ + c·2¹⁰⁴).

Warum nicht NaN mit Nutzlast: Viele Pfade (CPU, JSON, Datenbanken) ersetzen
jedes NaN durch ein einziges. Reguläre Zahlen bleiben beim Kopieren erhalten,
lassen sich vergleichen und liegen geschlossen am unteren Ende der Skala.

### 6.2 Fehlercodes

Ein Messwert der Firmware ist `struct fval { float value; int16_t state; }`.
`state >= 0` ist ein gültiger Wert (die Alarmbits 13 und 14 gehören dazu),
`state < 0` ein Fehler. **Der Encoder entscheidet zuerst nach `state`**; im
Fehlerfall kann `value` einen alten Messwert enthalten und wird nicht gelesen.

| `state` | Code | Decodiert |
|---|---:|---|
| ≥ 0 | – | Messwert |
| −2000 … −3022 | `−state − 2000 + 1` (1 … 1023) | `state = −(2000 + Code − 1)` |
| jeder andere negative Wert | 0 | unbekannter Fehler, Nummer nicht übertragen |

```c
/* Nur im Zweig state < 0. Vor dem Negieren auf 32 Bit erweitern. */
int32_t offset = -(int32_t)state - TB_ERR_BASE;            /* TB_ERR_BASE = 2000 */
uint16_t code = (offset >= 0 && offset <= 1022) ? (uint16_t)(offset + 1) : 0U;
uint16_t bits16 = (uint16_t)(0xF800U | code);
uint32_t bits32 = 0xFF000000U | (uint32_t)code;
```

Beide Breiten tragen dieselbe Nummer. Code 0 steht für alles außerhalb des
Bereichs; eine Begrenzung auf die nächste gültige Nummer ergäbe eine falsche
Diagnose. F32-Codes über 1023 sind reserviert und werden nicht erzeugt; ein
Decoder meldet sie wie Code 0.

| Beispiel | `state` | Code | F16 | F32 |
|---|---:|---:|---|---|
| Fremdfehler, z. B. −5 | −5 | 0 | `F800` | `FF000000` |
| `TB_CMD_UNKNOWN` | −2000 | 1 | `F801` | `FF000001` |
| `TB_ERR_DRIVER` | −2113 | 114 | `F872` | `FF000072` |
| `TB_SENSOR_NO_REPLY` | −2141 | 142 | `F88E` | `FF00008E` |
| `TB_SENSOR_CRC` | −2142 | 143 | `F88F` | `FF00008F` |
| `TB_SENSOR_OPEN` | −2143 | 144 | `F890` | `FF000090` |
| `TB_SENSOR_SHORT` | −2144 | 145 | `F891` | `FF000091` |
| `TB_SENSOR_RANGE` | −2145 | 146 | `F892` | `FF000092` |
| `TB_MODEM_OVERFLOW` | −2308 | 309 | `F935` | `FF000135` |
| Obergrenze | −3022 | 1023 | `FBFF` | `FF0003FF` |

Die Zuordnung hängt an `TB_ERR_BASE == 2000`; der Encoder prüft das zur
Buildzeit. Eine andere Basis verschöbe die Bedeutung gespeicherter Dateien.

### 6.3 Gültige Werte: Begrenzung und Sonderwerte

| Eingang bei `state >= 0` | Ausgabe |
|---|---|
| F16, endlich, kleiner als −32752 | −32752, `F7FF` |
| F16, endlich, größer als 65504 | 65504, `7BFF` |
| F16, endlich, im Bereich | nächster darstellbarer Wert, bei Gleichstand gerade Mantisse |
| F32, endlich, im Fehlerband | `FEFFFFFF` |
| F32, sonst endlich | bitgenau, auch −0 und Subnormalzahlen |
| +Inf / −Inf | F16 `7C00` / `FC00`, F32 `7F800000` / `FF800000` |
| NaN | ein positives Quiet-NaN: F16 `7E00`, F32 `7FC00000` |

- Reihenfolge im Encoder: Fehlerstatus, dann NaN/Inf, dann Begrenzung, dann
  Rundung. Die untere F16-Grenze wird **vor** der Rundung geprüft: −32760
  würde sonst zu `F800` gerundet und wäre ein Scheinfehler.
- Die Begrenzung ist im Dateiformat nicht markiert. Ein Messbereichsfehler des
  Sensors bleibt ein TB-Fehler (`TB_SENSOR_RANGE`) und wird nicht begrenzt.
- F16 kennt Subnormalzahlen bis 2⁻²⁴; Beträge bis 2⁻²⁵ werden ±0.

### 6.4 Genauigkeit

F16 hat 11 signifikante Bits, also gut drei Dezimalstellen. Schrittweiten:

| Wert | F16-Schritt |
|---|---|
| 20 °C | 0,015625 °C |
| 1000 mbar | 0,5 mbar |
| 3000 mV (HK 90) | 2 mV |
| 6500 mV (HK 90) | 4 mV |
| 10000 mAh (HK 93) | 8 mAh |

Ganze Zahlen sind bis 2048 exakt (HK 98, Bewegungen seit der letzten Messung).
Für hochauflösende Temperatur- oder Druckmessungen F32 lassen. Soll ein
HK-Zähler exakt bleiben, ihn zusätzlich als regulären F32-Kanal aufzeichnen.

### 6.5 Regeln für den Umgang mit den Werten

1. **Zuerst die Rohbits auf Fehler prüfen**, erst dann in eine Zahl wandeln.
   Mit einem Fehlerwert wird nie gerechnet: `×2` macht aus jedem F32-Code
   −Inf, ein Mittelwert mit einem einzigen Fehlerwert ist wertlos.
2. **Nie zwischen F16 und F32 casten.** `F890` als Zahl ist −37376 und in F32
   ein gewöhnlicher Wert; `FF000090` als F16 wäre −Inf. Beim Wechsel der
   Breite den Code auslesen und in der Zielbreite neu bilden.
3. **Text und JSON:** F16-Fehlerwerte sind ganze Zahlen und bleiben als Text
   exakt. F32 braucht neun signifikante Stellen. NaN und ±Inf sind in JSON
   nicht darstellbar und werden dort `null` mit getrenntem Status.
4. Das alte LTX-Schema (`FC00` bzw. `FF800000` als Fehlerbasis) gilt hier
   nicht. Diese Bitmuster bedeuten −Inf.

## 7. Decoder

Ein Decoder verarbeitet einen beliebigen zusammenhängenden Ausschnitt der
Datei und kennt zwei Zustände: **außerhalb** eines Satzes (Text) und **im**
Satz.

Außerhalb eines Satzes:

- Bytes bis zum nächsten `FE` sind Text (UTF-8, Zeilenende `0A`).
- `FE` + Code eines Messsatzes oder `08`: Satz beginnt. `FE 07`: Transfer OK.
  `FE 03`: ohne Wirkung.
- `FE 00`, `FE 01` und reservierte Codes sind ungültig: melden, die zwei Bytes
  überspringen. `FE FE`: nur das erste `FE` überspringen, das zweite kann ein
  Anfang sein.
- `FE` als letztes Byte: auf das nächste Byte warten.

Im Satz:

- Nutzbytes nach [Abschnitt 3.4](#34-satzende) lesen. Mit dem letzten
  erwarteten Byte ist der Satz fertig und wird **ohne Blick auf das Folgebyte**
  ausgegeben.
- `FE` + Code größer 1 (auch BREAK): der offene Satz ist unvollständig und
  wird verworfen. BREAK wird verbraucht; jeder andere Code wird als neuer
  Anfang verarbeitet.
- Formatfehler (Steuerbyte `40`, Kanal ≥ 90, Sprung rückwärts, Block über
  Kanal 89 hinaus, zweite Maske außerhalb `81`…`87`): Satz verwerfen, melden,
  außerhalb weiterlesen. Keine Teildaten ausgeben.
- Ende des Ausschnitts: den offenen Satz ab seinem Startpaar aufbewahren und
  dem nächsten zusammenhängenden Ausschnitt voranstellen. Ein Transportblock
  beendet keinen Satz. Erst am endgültigen Dateiende ist ein offener Satz
  unvollständig.

Der Dateizeiger zählt die gelesenen Dateibytes einschließlich Escape-Paaren.

**Ausschnitt ohne bekannten Anfang.** Der automatische Transfer sendet nach
einem größeren Rückstand nur die neuesten 676 Byte; der Ausschnitt kann mitten
in einem Satz oder zwischen den Bytes eines Paars beginnen. Ein Decoder
behandelt dann alles bis zum ersten `FE` + Code größer 1 als „unbekannt“
(`FE 00` und `FE 01` darin sind keine Fehler) und ist ab diesem Code
synchron. Ist der unbekannte Anfang gültiger Text, wird er als Text gezeigt.

## 8. Einstellungen am Gerät

| Parameter | Wert | Wirkung |
|---|---:|---|
| `sysconf` | 400 | Vorgabe: Binärformat, LED, Schwelle 16 |
| `sysconf` | 144 | wie bisher, Textformat |
| `#0.action` | 1 → 9 | Aufzeichnung F32 → F16 |
| `#1.action` | 3 → 11 | Cache + Aufzeichnung, zusätzlich F16 |
| `#2.action` | 5 → 13 | Alarm + Aufzeichnung, zusätzlich F16 |

Bit 8 gehört zu `sysconf`; der gleich große Wert in `hkflags` wählt HK 98.
Umschalten: `alt | 256` bzw. `alt & ~256`, die Bits 0–7 (Lagesensor, LED)
bleiben. Bit 3 von `action` wirkt nur im Binärformat. Beides gilt ab dem
nächsten Datensatz; bereits geschriebene Sätze ändern sich nicht.

```text
par set sysconf=144        Textformat (RAM; mit "par write" dauerhaft)
par set sysconf=400        Binärformat
par set #0.action=9        Kanal 0 als float16
```

Eine `iparam.utp` ohne `sysconf`-Zeile bedeutet die Vorgabe, seit dieser
Version also Binärformat.

## 9. Server

| Datei | Inhalt |
|---|---|
| `utx_server/user/sw/UtdDecode.php` | Decoder nach [Abschnitt 7](#7-decoder): `decode()`, `value()`, `numberText()`, `lines()` |
| `utx_server/user/sw/PayloadText.php` | Klartext der `F`-Blöcke; Dateien `*.utd` laufen durch den Decoder |
| `utx_server/user/sw/user_hook.php` | bewahrt je Gerät den Stand der letzten `*.utd`-Datei auf (`utd-state.json`) |

Der UTX-Kern bleibt unberührt: Die Decodierung gehört zur User-Software. Die
Originalbytes jedes Blocks stehen weiterhin in `payload_b64` des
Protokoll-Logs; `payload_str` zeigt Binärbytes dort als Ersatzzeichen.

### 9.1 Anzeige in `admin/files.php`

Die Textdatei je Block zeigt den Dateiinhalt zeilenweise. Binärsätze erscheinen
als die Zeile, die der Logger im Textformat geschrieben hätte:

```text
Dateiinhalt: 58 Byte; 3 Binärsätze als Text dargestellt (Zeilen mit ">").
  > <TRANSF.OK>
  > !*1797525279 0:0.08163881 1:0.010275155 2:0.081608295 3:0.02302508
  > !*1797525339 0:0.068680525 1:0.010305658 2:0.04640782 3:0.03382291 90:6464 91:21.23 92:45.78 93:3.545
```

| Zeilenanfang | Bedeutung |
|---|---|
| `\|` | Textzeile der Datei, unverändert |
| `>` | decodierter Binärsatz oder Transfercode |
| `?` | Bytes, aus denen kein Satz wurde (verworfen, ungültig, ohne Anfang), als Hex |

Beginnt ein Ausschnitt mitten in einem Satz oder in einem UTF-8-Zeichen
(z. B. im `°` der Einheitenzeile), stehen nur die Bytes bis zur ersten
lesbaren Stelle als Hex da; die Zeilen dahinter erscheinen als Text.

Darstellung der Werte:

- Ganze Zahlen unverändert (`6464`), sonst die **kürzeste Dezimalzahl, die
  genau diese Bits ergibt** (`21.23` für F16 `4D4F`). F32-Werte zeigen damit
  die volle Auflösung des Geräts, nicht die gerundeten Stellen des Textformats.
- Fehler `ErrN` mit der TB-Nummer wie im Textformat (`Err2143`); `Err?`, wenn
  die Nummer nicht übertragen wurde.
- `nan`, `inf`, `-inf`; ein Satz ohne Zeit beginnt mit `!-` bzw. `!*-`.
- Ein Block, der nur Text enthält, wird wie bisher gezeigt.

### 9.2 Sätze über Blockgrenzen

Endet ein Block mitten in einem Satz, legt der Hook dessen Anfang in
`user/data/<mac>/utd-state.json` ab (Dateiname, CTIME, Positionen, Rest). Der
nächste Block wird damit fortgesetzt, wenn er dieselbe Datei (Name und CTIME)
betrifft und genau an der erwarteten Position beginnt; derselbe Block noch
einmal (Wiederholung nach verlorener Antwort) ergibt dieselbe Anzeige. In
allen anderen Fällen (Lücke, Rotation, anderes Gerät) steht der Block für
sich: bei POS0 = 0 synchron, sonst nach der Regel für Ausschnitte ohne
bekannten Anfang.

## 10. Referenzvektoren

Die Hexzeilen sind die **gespeicherten Dateibytes** einschließlich Escaping.
Sie stehen maschinenlesbar in [utd-vectors.json](utd-vectors.json) mit den
Eingangswerten und der erwarteten Anzeige. V1 bis V5 und V12 verwenden außer V4 die Zeit 1704067200
= `65 92 00 80`.

**V1 · Zwei F16-Werte und ein F32-Wert.** Kanal 0 = 20,5 und Kanal 1 = −1,25
als F16, Kanal 2 = 1000 als F32, keine HK. 17 Byte.

```text
FE 02 65 92 00 80 42 4D 20 BD 00 01 44 7A 00 00 80
!1704067200 0:20.5 1:-1.25 2:1000
```

**V2 · Kanallücke, Kabelbruch in beiden Breiten, HK.** Kanal 0 = 20,5 (F16),
Kanal 1 fehlt, Kanal 2 und 3 `TB_SENSOR_OPEN` als F16 und F32, HK 90 = 3000 mV,
HK 93 = 0,5 mAh (Maske `89`). Das `FF` des F32-Fehlers belegt zwei Bytes.

```text
FE 02 65 92 00 80 41 4D 20 00 02 41 F8 90 01 FE 01 00 00 90 89 69 DC 38 00
!1704067200 0:20.5 2:Err2143 3:Err2143 90:3000 93:0.5
```

**V3 · Alarm, erster Kanal 3, nur HK 98.** Kanal 3 = 21 (F16) mit HIGH-Alarm,
HK 98 = 10. Code `14` = `04` + `10`: nach der leeren ersten Maske `80` folgt
`82` für HK 98.

```text
FE 14 65 92 00 80 00 03 41 4D 40 80 82 49 00
!*1704067200 3:21 98:10
```

**V4 · Escaping in Zeit und Wert.** Zeit 1711210240 = `65 FE FF 00`, Kanal 0
mit den F32-Bits `3F FE FF 0A`. Das `0A` im Wert ist kein Zeilenende.

```text
FE 02 65 FE 00 FE 01 00 01 3F FE 00 FE 01 0A 80
!1711210240 0:1.9921582
```

**V5 · Begrenzung, Sonderwerte, unbekannter Fehler.** Sechs F16-Kanäle:
−32760, +70000, +Inf, −Inf, NaN und `state = −5` bei beliebigem altem Wert.

```text
FE 02 65 92 00 80 46 F7 FE 01 7B FE 01 7C 00 FC 00 7E 00 F8 00 80
!1704067200 0:-32752 1:65504 2:inf 3:-inf 4:nan 5:Err?
```

**V6 · Ohne Zeit, ohne HK.**

```text
FE 05 41 4D 20 80
!- 0:20.5
```

**V7 · Alarm ohne Zeit, HK 90.** Kanal 0 = −1,25 (F16) mit LOW-Alarm,
HK 90 = 3000 mV. Der Satz endet mit dem letzten Byte des HK-Werts.

```text
FE 06 41 BD 00 81 69 DC
!*- 0:-1.25 90:3000
```

**V8 · Ohne Zeit, beide HK-Masken.** HK 90 = 3000 mV, HK 98 = 10.

```text
FE 15 41 4D 20 81 69 DC 82 49 00
!- 0:20.5 90:3000 98:10
```

**V9 · BREAK nach einem abgebrochenen F16-Wert.** Vom ersten Wert liegt nur
`4D` vor. BREAK verwirft den Satz; `<RESET>` ist lesbar, danach folgt V6.

```text
FE 05 41 4D FE 03 3C 52 45 53 45 54 3E 0A FE 05 41 4D 20 80
<RESET>
!- 0:20.5
```

**V10 · Transfer OK vor einem Satz.**

```text
FE 07 FE 05 41 4D 20 80
<TRANSF.OK>
!- 0:20.5
```

**V11 · Transfer ERROR −2053 und −2, danach Text.** Bei −2 = `FF FE` sind
beide Ergebnisbytes maskiert.

```text
FE 08 F7 FB FE 08 FE 01 FE 00 3C 43 4F 4F 4B 49 45 3A 31 3E 0A
<TRANSF.ERR:-2053>
<TRANSF.ERR:-2>
<COOKIE:1>
```

**V12 · Dateianfang nach einem Reset.** BREAK, `<RESET>`, Transfer OK,
Cookie und Einheiten als Text, dann Kanal 0 = 20,5 (F32) mit HK 90 = 3000 mV.

```text
FE 03 3C 52 45 53 45 54 3E 0A FE 07
3C 43 4F 4F 4B 49 45 3A 37 3E 0A 21 55 20 54 69 6D 65 20 30 3A C2 B0 43 20 39 30 3A 6D 56 0A
FE 02 65 92 00 80 01 41 A4 00 00 81 69 DC
<RESET>
<TRANSF.OK>
<COOKIE:7>
!U Time 0:°C 90:mV
!1704067200 0:20.5 90:3000
```

## 11. Grenzen

- **Lückenlose Spiegelung.** Nach längerer Offline-Zeit sendet der
  automatische Transfer nur die neuesten 676 Byte. Der Server zeigt jeden
  empfangenen Block, fordert fehlende Bereiche aber nicht nach und führt keine
  zusammengesetzte Kopie der Datei. Vollständigkeit vor der Rotation nach
  `data_old.utd` braucht ein eigenes Nachlade-Verfahren.
- **Dauerhafte Ablage und Auswertung.** Decodiert wird für die Anzeige. Eine
  Ablage der Werte als Zeitreihe (mit Einheiten aus `!U Time`, Zuordnung zum
  `COOKIE`, Erkennung doppelter und überlappender Blöcke) ist nicht Teil
  dieser Version.
- **Sätze ohne Zeit** schreibt der Logger nicht. Soll ein Zeitpunkt aus einem
  Messintervall rekonstruiert werden, braucht das eine eigene Vereinbarung.
- **Verfälschte Bytes** innerhalb eines Satzes werden nicht erkannt
  ([Abschnitt 5](#5-break-und-wiederanlauf)).
- Eine später unverträgliche Variante bekommt neue Startcodes; die
  reservierten Codes bleiben dafür frei.
