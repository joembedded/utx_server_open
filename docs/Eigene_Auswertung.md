# Eigene Auswertung

Der Server legt die Daten der Geräte als Text ab. Wer sie weiterverarbeiten
will (in eine Datenbank schreiben, Alarme verschicken, einem Gerät ein
Kommando zurückgeben), hängt eigene Logik an den **User-Webhook**. Der Kern
des Servers (`sw/`) bleibt dabei unverändert.

- [So hängt es zusammen](#so-hängt-es-zusammen)
- [Die Funktion userCommand()](#die-funktion-usercommand)
- [Beispiel: Messwerte auslesen](#beispiel-messwerte-auslesen)
- [Aufruf des Webhooks](#aufruf-des-webhooks)
- [Webhook auf einem anderen Rechner](#webhook-auf-einem-anderen-rechner)
- [Zeitverhalten und Fehler](#zeitverhalten-und-fehler)
- [Eigene Wire-Bytes](#eigene-wire-bytes)

## So hängt es zusammen

```text
Gerät ──UTX──▶ Server (sw/) ──HTTP-POST──▶ user/sw/user_hook.php
                  │   entschlüsselt, prüft,        legt Textdatei ab,
                  │   setzt Blöcke zusammen        ruft userCommand()
Gerät ◀──UTX── Antwort ◀── Kommando oder nichts ◀──┘
```

Der Webhook bekommt jeden **vollständigen, geprüften** Anwendungsblock eines
Geräts und anschließend die Antwort, die der Server dafür erzeugt hat. Er ist
ein eigenes kleines Programm aus drei Dateien in `user/sw/`:

| Datei | Aufgabe |
|---|---|
| `user_hook.php` | Nimmt den Aufruf an, schreibt die Textdatei, ruft `userCommand()` |
| `PayloadText.php` | Macht aus einem Block lesbaren Text |
| `UtdDecode.php` | Liest die Datensätze der Logdatei `data.utd`, auch die binären |

## Die Funktion userCommand()

In `user/sw/user_hook.php` steht:

```php
/** Eigene Auswertung hier ergänzen. Rückgabe z. B. 'help' oder null. */
function userCommand(string $mac, string $payload): ?string
{
    return null;
}
```

| Parameter | Inhalt |
|---|---|
| `$mac` | Geräte-ID als 16 kleine Hexziffern |
| `$payload` | Der vollständige Block des Geräts als Bytes, beginnend mit dem Wire-Byte (`S`, `F`, `D`); Aufbau in [Payloads des Loggers](Payload.md) |

Die Funktion wird aufgerufen, nachdem die Textdatei geschrieben ist.

| Rückgabe | Wirkung |
|---|---|
| `null` | Der Server antwortet dem Gerät mit der Uhrzeit (`t`) |
| Text, 1 bis 512 druckbare ASCII-Zeichen | Der Server sendet ihn dem Gerät als Kommando (`z`), z. B. `'sys bat'` |

Liegt für das Gerät ein [Auftrag](Betrieb.md#aufträge-an-ein-gerät) bereit,
hat dieser Vorrang; das Kommando aus `userCommand()` entfällt dann und wird
nicht aufgehoben.

Ein Kommando nur zurückgeben, wenn es etwas zu tun gibt. Wer bei jedem
Aufruf dasselbe Kommando liefert, lässt das Gerät es bei jedem Transfer
ausführen.

## Beispiel: Messwerte auslesen

Ein Block kann aus mehreren Teilen bestehen, typisch Status `S` und danach
ein Dateibereich `F` mit den neuen Messwerten. Jeder Teil beginnt mit seinem
Wire-Byte und einer Länge von vier Byte. Das Beispiel sucht den `F`-Teil
einer Logdatei und liefert die Messungen als Liste:

```php
/**
 * Messungen aus einem Block des Geräts: je Messung Zeit, Alarm und Werte.
 * Ein Wert ist eine Zahl oder, bei einem Fehler des Kanals, 'ErrN'.
 */
function measurements(string $payload): array
{
    $out = [];
    for ($pos = 0; $pos + 5 <= strlen($payload); $pos += 5 + $length) {
        $length = unpack('N', $payload, $pos + 1)[1];
        if ($payload[$pos] !== 'F') continue;                 // S oder D überspringen
        $body = substr($payload, $pos + 5, $length);
        $end = strpos($body, "\0");                            // Dateiname endet mit NUL
        if ($end === false || strlen($body) < $end + 10) break;
        $name = substr($body, 0, $end);
        $pos0 = unpack('N', $body, $end + 6)[1];               // FLAGS 1, CTIME 4, POS0 4
        if (!str_ends_with(strtolower($name), '.utd')) break;
        [$items] = UtdDecode::decode(substr($body, $end + 10), $pos0 === 0);
        foreach ($items as $item) {
            if ($item['type'] === 'values') {                  // binärer Datensatz
                $values = [];
                foreach ($item['values'] as $v) {
                    $values[$v['channel']] = $v['error'] ? $v['text'] : $v['value'];
                }
                $out[] = ['time' => $item['time'], 'alarm' => $item['alarm'], 'values' => $values];
            } elseif ($item['type'] === 'text') {              // Textzeilen
                foreach (explode("\n", $item['bytes']) as $line) {
                    if (!preg_match('/^!(\*?)(\d+)((?: \d+:\S+)*)$/D', $line, $m)) continue;
                    $values = [];
                    foreach (explode(' ', trim($m[3])) as $pair) {
                        if ($pair === '') continue;
                        [$channel, $value] = explode(':', $pair, 2);
                        $values[(int)$channel] = is_numeric($value) ? (float)$value : $value;
                    }
                    $out[] = ['time' => (int)$m[2], 'alarm' => $m[1] === '*', 'values' => $values];
                }
            }
        }
    }
    return $out;
}
```

Verwendet in `userCommand()`:

```php
function userCommand(string $mac, string $payload): ?string
{
    foreach (measurements($payload) as $m) {
        // $m['time']: Unix-Zeit der Messung; $m['values'][0]: Kanal 0, …
        // hier z. B. in eine Datenbank schreiben
    }
    return null;
}
```

Zu beachten:

- Das Gerät schreibt Messungen je nach Einstellung als Text oder binär; das
  Beispiel liest beides. Format: [Binäre Messdaten](Binaere_Messdaten.md).
- Kanäle ab 90 sind Housekeeping-Werte. Welche Einheit ein Kanal hat, steht
  in der Zeile `!U Time …` der Datei.
- `$v['value']` kann auch `NAN` oder `±INF` sein, wenn das Gerät das so
  gemessen hat.
- Ein Bereich kann mitten in einem Datensatz enden oder beginnen. Im
  laufenden Betrieb endet er am Dateiende und damit an einer Satzgrenze; wer
  Dateien blockweise [abholt](Betrieb.md#datei-vom-gerät-holen), setzt die
  Blöcke nach `POS0` zusammen und decodiert das Ganze. `UtdDecode::decode()`
  gibt dafür als zweiten Wert den Rest eines offenen Satzes zurück, der vor
  den nächsten Block gehört.
- Nach einer verlorenen Antwort sendet ein Gerät denselben Bereich noch
  einmal. Wer Messungen speichert, verhindert Dubletten über Gerät und Zeit.

Den Status eines Geräts (Teil `S`, Tag `'0'`) liest man so, wenn `$part` beim
Tag beginnt:

```php
$f = unpack('Cstatus/Ncookie/Nruntime/nfw/ntype', substr($part, 1, 13));
$version = ($f['fw'] >> 11) . '.' . (($f['fw'] >> 5) & 31) . '.' . ($f['fw'] & 31);
$alarm = (bool)($f['status'] & 0x04);
```

## Aufruf des Webhooks

Der Server ruft `user_hook.php` mit einem HTTP-POST und
`Content-Type: application/json` auf:

```json
{
  "mac": "7f51ceffe2e64b67",
  "session_id": "80b5d5036948",
  "transport": "udp",
  "event": "Data2Server-5",
  "payload_b64": "Rw=="
}
```

| Feld | Inhalt |
|---|---|
| `mac` | Geräte-ID |
| `session_id` | Kennung der Session im Paketlog; kein Geheimnis und kein Zugriffsschlüssel |
| `transport` | `udp` oder `http` |
| `event` | `Data2Server-N`: Block vom Gerät, N ist der Zähler seines letzten Pakets. `Server2Data-N`: die Antwort des Servers darauf |
| `payload_b64` | Die Bytes des Blocks, Base64 |

Geräteschlüssel und Sitzungsschlüssel bleiben beim Server; der Webhook sieht
nur entschlüsselte Nutzdaten.

Die Antwort des Webhooks auf `Data2Server` ist `{"command": null}` oder
`{"command": "TEXT"}` (oder HTTP 204 ohne Inhalt). Auf `Server2Data` wird
keine Antwort ausgewertet; der Aufruf dient nur der Ablage. Teilstücke,
Schlüsselaustausch und verworfene Pakete lösen keinen Aufruf aus.

Die Textdateien heißen
`user/data/<mac>/JJJJ-MM-TT-payload-RX-<Kennung>.txt` bzw. `…-TX-…`; im Kopf
stehen Zeit, Session und Ereignis, damit sie sich dem Paketlog zuordnen
lassen.

## Webhook auf einem anderen Rechner

Der Ordner `user/` kann auf einem anderen Webserver liegen als der UTX-Server.
Dann braucht der Aufruf HTTPS und ein gemeinsames Geheimnis.

Beim UTX-Server in `sw/local.php`:

```php
'user_hook_url' => 'https://example.org/user/sw/user_hook.php',
'user_hook_token' => 'GEMEINSAMES_GEHEIMNIS',
```

Beim Webhook in `user/sw/local.php`:

```php
<?php
return ['token' => 'GEMEINSAMES_GEHEIMNIS'];
```

Der Server schickt das Geheimnis im Kopf `X-UTX-Token`. **Ohne** Token nimmt
der Webhook nur Aufrufe vom selben Rechner an (`127.0.0.1`, `::1`). Steht ein
Proxy davor, ebenfalls ein Token setzen. Mit `'user_hook_url' => null` läuft
der Server ganz ohne Webhook; er beantwortet die Geräte weiter mit Uhrzeit
und Aufträgen, legt aber keine Textdateien ab.

## Zeitverhalten und Fehler

- Der Aufruf geschieht, **während das Gerät auf seine Antwort wartet**. Der
  Server wartet höchstens 0,5 s auf die Verbindung und 1,5 s insgesamt.
  Langsame Arbeit (Mail, fremde Dienste) gehört in eine eigene Warteschlange,
  nicht in `userCommand()`.
- Scheitert der Aufruf für einen Block vom Gerät, bekommt das Gerät **keine
  Antwort** und sendet die Daten später noch einmal. Im Paketlog steht
  `user_hook_error`. Dabei kann eine Textdatei doppelt entstehen, wenn der
  Webhook zwar gespeichert, aber zu spät geantwortet hat.
- Scheitert der Aufruf für die Antwort des Servers, geht die Antwort trotzdem
  an das Gerät.
- Der Webhook darf für dasselbe Gerät keine Funktion des UTX-Servers aufrufen;
  das Gerät ist während des Aufrufs gesperrt.
- Bei einer Installation auf einem Rechner braucht Apache einen freien
  Prozess für den Webhook, zusätzlich zu dem für die Anfrage des Geräts.

## Eigene Wire-Bytes

Das erste Byte eines Blocks bestimmt seine Bedeutung. Die Logger-Firmware
belegt `S`, `F`, `D` (Gerät) und `t`, `z`, `r`, `g` (Server), dazu `G` als
Abfrage ohne Daten; im Testmodus sind außerdem `@ A B C X` und `a b c x`
belegt. Alle anderen Bytes kann eine eigene Firmware frei verwenden, zum
Beispiel `H` bis `R` und `T` bis `W`. Solche Blöcke erreichen den Webhook
unverändert; `PayloadText` schreibt für sie nur dann eine Textdatei, wenn ihr
Inhalt lesbarer Text ist, `userCommand()` wird in jedem Fall aufgerufen.
