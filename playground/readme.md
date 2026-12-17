# Playground

Hier liegen Hilfsprogramme und Testdaten. Der UTX-Server braucht diesen
Ordner nicht. Beim Veröffentlichen des Servers die Testdaten lokal lassen.

## UTX-Dateidecoder

1. [utx_file_decode.html](utx_file_decode.html) über einen Webserver öffnen.
   Unter XAMPP mit `C:\html` als Webroot führt dieser
   [lokale Link](http://localhost/wrk/jpiot/utx_server_open/playground/utx_file_decode.html)
   direkt zum Decoder. Der Browser lädt das JavaScript-Modul über HTTP.
2. **Datei auswählen** oder eine per BLE heruntergeladene `.utd`-Datei in
   das Feld ziehen. Die Datei wird nur im Browser gelesen. **Beispiel laden**
   ruft die mitgelieferte [data_test001.utd](testdata/data_test001.utd) ab.
3. Unter **Ausgabe** zwischen Klartext, CSV (deutsch) und CSV (international)
   wählen. **Kopieren** und **TXT speichern** bzw. **CSV speichern** übernehmen
   die aktuelle Ansicht. CSV steht zur Verfügung, sobald die Datei mindestens
   eine gültige Messung enthält.

Der Decoder liest die Messdatei selbst. Ein JSONL-Protokoll oder ein ganzer
UTX-Payload enthält zusätzlich Transportdaten und ist dafür ungeeignet.
[Textzeilen](../docs/Payload.md#dateiinhalt-von-datautd) und
[Binärsätze](../docs/Binaere_Messdaten.md) dürfen beliebig wechseln.

### Klartext (TXT)

Auszug aus der Beispieldatei mit 584 Ausgabezeilen

```text
<TRANSF.OK>
2026-12-17T19:32:13Z Alarm=1 0:-0.0011556149 1:-0.047037885 2:0.06474733 3:0.03821525
2026-12-17T19:33:13Z Alarm=1 0:-0.0071772337 1:-0.015224531 2:0.02948606 3:0.044590265 90:6492 91:20.58 92:45.72 93:11.39
```

- Die UTX-Zeit erscheint im ISO-8601-Format. Aus `1797535933` wird
  `2026-12-17T19:32:13Z`. Das `Z` steht für UTC. Die Zeitstempel lassen sich
  als Text chronologisch sortieren. Bei fehlender Zeit steht ein `-`.
- Der Alarmstern wird als `Alarm=1` dargestellt. Messungen ohne Alarm tragen
  `Alarm=0`. Das führende `!` entfällt auch bei `!U Time`. Die TXT-Datei
  enthält UTF-8-Text, damit Einheiten wie `°C` erhalten bleiben.
- `<RESET>`, `<COOKIE:…>` und Transfermeldungen bleiben in Dateireihenfolge.
  `Err2143` steht beispielsweise für einen Sensorfehler.
- `? Byte …` meldet die Position eines fehlerhaften oder unvollständigen
  Satzes, gezählt ab 0. Unvollständige Messungen werden verworfen.

### Messwerte (CSV)

Die CSV-Datei enthält eine Kopfzeile und je Messung eine Zeile in
Dateireihenfolge. Das Beispiel enthält 388 Messungen. Statusmeldungen,
Einheiten, Cookies und Decodierhinweise stehen nur im Klartext.

| Spalte | Inhalt |
|---|---|
| `Zeit_UTC` | ISO-8601-Zeitstempel in UTC |
| `Unix_s` | Ursprüngliche Unix-Sekunden des Loggers |
| `Alarm` | 1 für Alarm, 0 für eine Messung ohne Alarm |
| `Kanal_0`, `Kanal_1`, … | Je eine Spalte pro vorhandenem Kanal, numerisch sortiert, einschließlich Housekeeping |

Fehlende Zeiten und Kanalwerte bleiben leer. Ein gemessener Nullwert
bleibt `0`. Fehlercodes wie `Err2143` stehen in der jeweiligen Kanalspalte.
Wenn der Logger die Kanalkonfiguration wechselt, vor der Auswertung die
Einheiten und Cookies im Klartext prüfen.

**CSV (deutsch)** trennt mit Semikolon und verwendet das Dezimalkomma.
**CSV (international)** trennt mit Komma und verwendet den Dezimalpunkt.
Beispiel für die internationale Variante mit vier Messkanälen

```csv
Zeit_UTC,Unix_s,Alarm,Kanal_0,Kanal_1,Kanal_2,Kanal_3
2026-12-17T16:58:13Z,1797526693,1,0.043435097,0.08043085,0.04369414,0.072500125
```

### JavaScript und Tests

[utx_decode.js](utx_decode.js) exportiert `utx_decode(input)`. Die Funktion
nimmt einen `ArrayBuffer`, ein `Uint8Array` oder einen Binärstring mit einem
Zeichen pro Byte an. Sie liefert einen String mit LF als Zeilentrenner.
Beim Einlesen müssen die Binärbytes erhalten bleiben.

```js
import { utx_decode, decodeUtd } from "./utx_decode.js";

const bytes = await file.arrayBuffer(); // file aus der Dateiauswahl
output.textContent = utx_decode(bytes);

// Für mehrere Ausgabeformate genügt ein Aufruf von decodeUtd.
const result = decodeUtd(bytes);
const { text, measurementCount } = result;
const international = result.csv();
const deutsch = result.csv({ german: true });
```

Der Test prüft die [Referenzvektoren](../docs/utd-vectors.json), Fehlerfälle
und die BLE-Beispieldatei. Aufruf im Projektverzeichnis mit Node.js ab 20.10

```sh
node --experimental-default-type=module playground/utx_decode.test.js
```
