# Datenablage

Der Server speichert ausschließlich in Dateien. Dieses Dokument nennt jede
Datei, die er anlegt, und ihre Felder. Alle Pfade sind relativ zum Ordner
`utx_server/`.

- [Überblick](#überblick)
- [Geräteordner](#geräteordner)
- [stat/device.json](#statdevicejson)
- [session/current.json](#sessioncurrentjson)
- [servercmd.json](#servercmdjson)
- [Paketlog](#paketlog)
- [Verworfene Pakete](#verworfene-pakete)
- [Messdateien](#messdateien)
- [Dateien des Servers selbst](#dateien-des-servers-selbst)
- [Was geheim ist](#was-geheim-ist)

## Überblick

```text
data/                               nur für den Server; über HTTP gesperrt
  var/7c/6f/7c6fed93436c29ea/       ein Ordner je Gerät
    stat/device.json                MAC, PSK, Blockgrößen
    session/current.json            Sitzungsschlüssel, Zähler, offener Block
    session/device.lock             Sperre für dieses Gerät
    servercmd.json                  Auftrag an das Gerät (falls vorhanden)
    dyn/2026-12-17.jsonl            Paketlog des Tages (UTC)
    dyn/2026-12-17.jsonl.1          Vorgänger nach Größenrotation
  rejected/dyn/2026-12-17.jsonl     verworfene Pakete aller Absender
  testdata/                         Dateien, die an Geräte gesendet werden dürfen
  admin-sessions/                   Anmeldungen der Verwaltungsseiten
  udp-status.json                   Zustand des UDP-Listeners
  *.lock, udp-command.json, login-rate.json, reset-version.json
user/data/                          Ablage der Auswertung; über HTTP gesperrt
  7c6fed93436c29ea/                 ein Ordner je Gerät
    2026-12-17-payload-RX-<16 Hexziffern>.txt
    2026-12-17-payload-TX-<16 Hexziffern>.txt
    utd-state.json
sw/local.php                        eigene Konfiguration und Passwort-Hash
user/sw/local.php                   Geheimnis des Webhooks (nur bei getrenntem Betrieb)
```

Alle JSON-Dateien sind UTF-8. Zustandsdateien werden vollständig in eine
temporäre Datei geschrieben, auf den Datenträger synchronisiert und dann
umbenannt; es gibt nie eine halb geschriebene Datei. Zeiten in Dateinamen und
Logs sind UTC.

## Geräteordner

Der Ordner eines Geräts heißt wie seine MAC in 16 kleinen Hexziffern und
liegt unter deren ersten beiden Bytes: MAC `7c6fed93436c29ea` →
`data/var/7c/6f/7c6fed93436c29ea/`. Er entsteht beim Anlegen des Geräts.
Ein Gerät ohne Ordner ist dem Server unbekannt.

## stat/device.json

```json
{"mac": "7c6fed93436c29ea",
 "psk": "000102030405060708090a0b0c0d0e0f",
 "created": "2026-12-17T16:31:45+00:00",
 "blocks": {"udp_down": 2400, "udp_up": 2400, "tcp_down": 2400, "tcp_up": 2400}}
```

| Feld | Inhalt |
|---|---|
| `mac` | Geräte-ID, 16 Hexziffern |
| `psk` | Geheimer Schlüssel des Geräts, 32 Hexziffern |
| `created` | Zeitpunkt des Anlegens |
| `blocks` | Blockgrößen in Datenbytes, ganze Zahlen 1 bis 15000 ([Betrieb](Betrieb.md#blockgrößen-je-gerät)) |

Der Server schreibt die Datei beim Anlegen und ergänzt fehlende
Blockgrößen. `blocks` darf von Hand geändert werden.

## session/current.json

Die eine aktuelle Session des Geräts, gemeinsam für UDP und HTTP. Die Datei
fehlt, solange es keine Session gibt.

| Feld | Inhalt |
|---|---|
| `profile` | Kennung des Speicherformats; passt sie nicht zur Serverversion, wird die Session verworfen |
| `key` | AES-128-Sitzungsschlüssel, 32 Hexziffern |
| `mac` | Geräte-ID |
| `transport` | Zuletzt genutzter Transport, `udp` oder `http` |
| `reply` | Richtung, in der dieser Zustand sendet (beim Server immer Antworten) |
| `tx` | Zuletzt vergebener Zähler für Pakete des Servers |
| `rx` | Zuletzt angenommener Zähler des Geräts |
| `bytes` | Bisher mit diesem Schlüssel übertragene Klartextbytes, beide Richtungen |
| `created` | Beginn der Session, Unix-Zeit |
| `active` | `false` nach dem Schlüsselaustausch (READY), `true` nach dem ersten gültigen Datenpaket |
| `failures` | Fehlerhafte Pakete in dieser Session |
| `block` | Bisher empfangene Teile eines in mehreren UDP-Paketen gesendeten Blocks (Base64), sonst `null` |
| `binding` | Absender des letzten gültigen Pakets (IP und Port); nur zur Information |
| `log_id` | Kennung der Session in den Logs (`session_id`) |
| `hello_hash` | SHA-256 des Schlüsselaustauschpakets; eine Wiederholung desselben Pakets setzt nichts zurück |

Die Datei darf **nicht von Hand geändert und nie aus einer älteren Kopie
wiederhergestellt** werden: Mit demselben Schlüssel darf kein Zähler zweimal
verwendet werden. Löschen ist jederzeit zulässig; das Gerät baut dann eine
neue Session auf.

## servercmd.json

Der Auftrag an das Gerät, bearbeitet über **Auftrag an das Gerät**
([Betrieb](Betrieb.md#aufträge-an-ein-gerät)).

```json
{"command": "sys update fw.bin", "remaining": 1, "status": "pending", "ack": 0,
 "file": {"name": "fw.bin", "crc": true, "ack": 2},
 "transfer": {"status": "pending", "offset": 4800, "awaiting": true, "sent_bytes": 2400,
              "errors": 0, "attempts": 1, "rejected": 0, "request": "…", "updated": 1797525793,
              "sha256": "…", "length": 319107, "crc32": "84ad3178"}}
```

| Feld | Inhalt |
|---|---|
| `command` | Kommandotext, ASCII 0x20 bis 0x7F |
| `remaining` | Verbleibende Sendeversuche |
| `status` | `pending` oder `done`, aus `remaining` abgeleitet |
| `ack` | Fehlt oder `null`: keine Bestätigung; 0 bis 3: Bestätigung mit so vielen Wiederholungen |
| `file.name`, `file.crc`, `file.ack`, `file.block_size` | Dateiauftrag ([Betrieb](Betrieb.md#datei-an-ein-gerät)) |
| `transfer.status` | `pending`, `done` oder `failed` |
| `transfer.offset` | Position des nächsten Blocks in der Datei |
| `transfer.awaiting` | Ein Block ist gesendet, sein Ergebnis steht aus |
| `transfer.sent_bytes` | Datenbytes des zuletzt gesendeten Blocks |
| `transfer.errors` | Verworfene Blöcke in Folge |
| `transfer.attempts` | Sendeversuche ohne bestätigten Fortschritt |
| `transfer.rejected` | Vom Gerät verworfene Blöcke insgesamt |
| `transfer.request` | SHA-256 der Anfrage, auf die der Block gesendet wurde (erkennt Wiederholungen des Geräts) |
| `transfer.updated` | Zeit der letzten Änderung, Unix-Zeit |
| `transfer.sha256`, `transfer.length`, `transfer.crc32` | Prüfsumme, Länge und CRC der Quelldatei |
| `transfer.error` | Fehlertext bei `failed` |

Der Server ändert diese Datei bei jeder Antwort an das Gerät. Die Seite
**Auftrag an das Gerät** weist deshalb veraltete Stände ab; wer die Datei
direkt bearbeitet, tut das, während das Gerät nicht sendet.

## Paketlog

`dyn/JJJJ-MM-TT.jsonl`: je Zeile ein JSON-Objekt, eine Zeile je angenommenem
Paket oder Ereignis.

```json
{"utc": "2026-12-17T16:35:44+00:00", "event": "Data2Server-4", "type": "Data2Server",
 "direction": "Device -> Server", "counter": 4, "frag": 0, "with_mac": true,
 "packet_bytes": 104, "payload_bytes": 76, "wire_byte_hex": "46", "wire_byte": "F",
 "public_key_bytes": null, "transport": "udp", "session_id": "0553771117c3",
 "session_status": "ACTIVE", "packet_hex": "…", "complete": true,
 "payload_b64": "…", "payload_str": "…"}
```

| Feld | Inhalt |
|---|---|
| `utc` | Zeit des Eintrags |
| `event` | `SRequest`, `SReply`, `Data2Server-N`, `Server2Data-N`, oder ein Ereignis wie `enrolled`, `expired`, `user_hook_error`, `servercmd_invalid` |
| `type` | Paketart ohne Zähler |
| `direction` | Richtung im Klartext |
| `counter` | Zähler des Pakets in seiner Richtung |
| `frag` | Fragmentcode: 0 ganzer Block, 1 erster Teil, 2 Fortsetzung, 3 letzter Teil |
| `with_mac` | Das Paket trägt die Geräte-ID (bei UDP und HTTP immer) |
| `packet_bytes` | Länge des UTX-Pakets, ohne den Längenrahmen von HTTP |
| `payload_bytes` | Klartextbytes dieses Pakets einschließlich Wire-Byte |
| `wire_byte_hex`, `wire_byte` | Erstes Klartextbyte; bei Fortsetzungsteilen das erste Byte dieses Teils |
| `public_key_bytes` | 32 beim Schlüsselaustausch, sonst `null` |
| `transport` | `udp` oder `http` |
| `session_id` | Kennung der Session (`log_id`); verbindet die Einträge einer Session und die Messdateien |
| `session_status` | `READY` oder `ACTIVE` |
| `packet_hex` | Das Paket, wie es übertragen wurde (verschlüsselt) |
| `complete` | Nur bei `Data2Server`: Der Block ist mit diesem Paket vollständig |
| `payload_b64` | Die entschlüsselten Bytes, Base64. Bei `Data2Server` der ganze Block, sobald er vollständig ist (vorher `null`); bei `Server2Data` die Bytes dieses Pakets |
| `payload_str` | Dieselben Bytes als Text; was kein gültiges UTF-8 ist, erscheint als Ersatzzeichen |
| `reason`, `trigger` | Bei Ereignissen: Grund und Auslöser ([Betrieb](Betrieb.md#logs-lesen)) |

`payload_b64` ist die verlustfreie Quelle für jede eigene Auswertung aus den
Logs. Sitzungsschlüssel und PSK stehen nie im Paketlog.

## Verworfene Pakete

`data/rejected/dyn/JJJJ-MM-TT.jsonl`, gemeinsam für alle Absender:

```json
{"utc": "2026-12-17T16:31:02+00:00", "event": "discard", "transport": "udp",
 "reason": "missing_session", "mac": "7f51ceffe2e64b67", "remote": "203.0.113.7:4711",
 "bytes": 44, "packet_hex": "…", "truncated": false}
```

Protokolliert werden Absender, Grund und höchstens 256 Byte des Pakets. Aus
einem Paket, das die Prüfung nicht besteht, wird nie Klartext gespeichert.

## Messdateien

`user/data/<mac>/JJJJ-MM-TT-payload-RX-<Kennung>.txt` für jeden vollständigen
Block eines Geräts, `…-TX-…` für die Antwort des Servers darauf. Die Kennung
ist zufällig; die Reihenfolge ergibt sich aus der Zeit im Kopf.

```text
UTC: 2026-12-17T16:35:44+00:00
Session: 0553771117c3
Ereignis: Data2Server-4
Transport: udp
Geltung: vollständiger Anwendungsblock (ggf. aus mehreren UDP-Fragmenten).

Richtung: IoT-Gerät -> Server
Vollständiger Payload-Block: 100 Byte; Zahlen: Big Endian.

Offset 0: Wire "S"
…
```

Der Kopf (bis zur Leerzeile) ordnet die Datei dem Paketlog zu: `Session` ist
dort `session_id`, `Ereignis` ist `event`. Darunter steht der Block Feld für
Feld; die Felder beschreibt [Payloads des Loggers](Payload.md), die Zeilen
einer Logdatei [Betrieb](Betrieb.md#messdateien).

`utd-state.json` merkt sich je Gerät, wo der letzte Bereich einer Logdatei
(`*.utd`) endete und ob dort ein Datensatz angefangen war, damit ein Satz über
zwei aufeinanderfolgende Bereiche vollständig angezeigt wird:

```json
{"name": "data.utd", "ctime": 1797525702, "pos": 1116,
 "in": {"carry": "", "synced": true},
 "next": 1174, "out": {"carry": "", "synced": true}}
```

| Feld | Inhalt |
|---|---|
| `name`, `ctime` | Datei und ihre Erstellungszeit am Gerät (eine neue Datei hat eine neue Zeit) |
| `pos`, `next` | Anfang und Ende des zuletzt empfangenen Bereichs |
| `in`, `out` | Stand am Anfang und am Ende dieses Bereichs: `carry` sind die Bytes eines offenen Datensatzes (Base64), `synced` sagt, ob die Stelle ein Satzanfang ist |

Die Datei darf gelöscht werden; dann steht der nächste Bereich für sich.

## Dateien des Servers selbst

| Datei in `data/` | Inhalt |
|---|---|
| `udp-status.json` | Prozessnummer, Startzeit, Adresse, Port und Lebenszeichen des UDP-Listeners; fehlt, wenn keiner läuft |
| `udp-listener.lock` | Gehört dem laufenden Listener; verhindert einen zweiten |
| `udp-command.json`, `udp-control.lock` | Anhalten und Starten über die Seite |
| `maintenance.lock` | Sperre für „Alle Geräte und Logs löschen“ |
| `admin-sessions/` | Anmeldungen der Verwaltungsseiten |
| `login-rate.json`, `login.lock` | Zähler der Anmeldeversuche |
| `reset-version.json` | Kennung des letzten vollständigen Löschens |

Sperrdateien (`*.lock`) sind leer und dürfen nicht gelöscht werden, solange
der Server läuft.

## Was geheim ist

| Datei | Enthält |
|---|---|
| `data/var/…/stat/device.json` | PSK des Geräts: wer ihn kennt, kann sich als Gerät oder als Server ausgeben |
| `data/var/…/session/current.json` | Sitzungsschlüssel: entschlüsselt den laufenden Verkehr |
| `sw/local.php` | Hash des Admin-Passworts, ggf. das Geheimnis des Webhooks |
| `user/sw/local.php` | Geheimnis des Webhooks |
| `data/admin-sessions/` | Laufende Anmeldungen |

Paketlogs und Messdateien enthalten keine Schlüssel, aber die Daten der
Geräte im Klartext.
