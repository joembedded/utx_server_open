# Serverprofil: UTX über HTTP und UDP

Das [UTX-Protokoll](UTX_crypto.md) legt Pakete, Schlüssel und Zähler fest.
Dieses Dokument beschreibt, wie dieser Server es über HTTP(S) und UDP
umsetzt: die Hülle um die Pakete, die Regeln einer Session und die Grenzen.
Es ist die Grundlage für ein Gerät oder eine Gegenstelle, die mit diesem
Server zusammenarbeiten soll.

- [Grundregel](#grundregel)
- [HTTP/TCP](#httptcp)
- [UDP](#udp)
- [Persistente Gerätesession](#persistente-gerätesession)
- [Grenzen](#grenzen)
- [Fragmentfrist und langsame NB-IoT-Strecken](#fragmentfrist-und-langsame-nb-iot-strecken)
- [Antwort des Servers](#antwort-des-servers)

![Handshake und Transportwechsel](session_handshake.svg)

## Grundregel

Jeder Austausch beginnt mit einem Gerätepaket. Der Server antwortet im selben
Verarbeitungsvorgang und erwartet keine weitere Bestätigung. Nach dessen Ende
bleiben keine Gerätesperren, Empfangsworker oder Geräteverbindungen reserviert.
Es gibt keine serverseitige ACK-Warteschlange und keine automatische Wiederholung.
Session- und Fragmentfristen begrenzen gespeicherte Zustände; sie blockieren keine
Paketverarbeitung. Der gemeinsame UDP-Listener bleibt für alle Geräte verfügbar.

Die MAC (Geräte-ID) ist in jedem UDP-/HTTP-Paket in beiden Richtungen Pflicht.
Der Server findet darüber die eine aktuelle Session des Geräts; der gültige
GCM-Tag authentifiziert das Paket. Pakete ohne MAC werden verworfen.

| Paket | Aufbau | Länge |
|---|---|---:|
| SRequest, SReply | Header 4 + MAC 8 + Public Key 32 | 44 Byte |
| Data2Server, Server2Data | Header 4 + MAC 8 + verschlüsselte Payload N + Tag 16 | N + 28 Byte |

![Gemeinsamer Verarbeitungspfad](server_pipeline.svg)

## HTTP/TCP

„TCP“ bedeutet hier **HTTP(S) über TCP**. Es gibt keinen zusätzlichen rohen
TCP-Listener und keinen WebSocket-Server.

`POST utx.php`, `Content-Type: application/octet-stream`.
Ein Request enthält genau `BE32(Paketlänge) || UTX-Paket`; maximal 65536 Bytes
UTX-Paket. Die Antwort enthält null oder mehrere ebenso gerahmte Pakete.
HTTP-Chunking und TCP-Segmentierung werden von Apache verarbeitet und verändern
diese Anwendungsrahmung nicht. UTX-FragCode muss hier immer 0 sein.

```text
HTTP-Anfrage:   [UTX-Paketlänge: 4 Byte, Big Endian] [UTX-Paket]
HTTP-Antwort:   kein Paket (Status 204) oder ebenso gerahmte Antwortpakete
```

Ein frisches Hello (SRequest) eröffnet eine neue Gerätesession. HTTP verwendet
keinen zusätzlichen Sessionheader. Die Antwort enthält ausschließlich `SReply`
mit MAC und Peer-Public-Key:
`C0 00 00 00 || MAC[8] || PublicKey[32]`, insgesamt 44 Byte.
Der Server erzeugt keine unaufgeforderte Aktivierung und eröffnet keine Verbindung.
Das erste gültige `Data2Server` innerhalb von 60 Sekunden aktiviert die Session.
Sende- und Empfangscounter sind unabhängig und gelten gemeinsam für UDP und HTTP.

Ungültige oder antwortlose Pakete liefern HTTP 204 ohne Klartext-Fehlerdetails.
HTTP-Methoden-/Größenfehler können 405/413 liefern. Ein identisch wiederholtes
Hello der aktuellen Session wird verworfen, auch über einen anderen Transport.
Ein frischer Hello-Request ersetzt die bisherige Gerätesession; Pakete mit dem
alten Schlüssel scheitern an der GCM-Prüfung.

## UDP

Ein Datagramm = ein UTX-Paket; maximal **800 Bytes einschließlich Header und Tag**.
Mit der obligatorischen MAC verbleiben 772 Klartextbytes. Es gibt keinen
äußeren Längenrahmen. Das Serverprofil unterstützt IPv4.

Die MAC wählt die Session unabhängig von Listener, IP und Quellport. Das Gerät
darf pro Übertragungszyklus UDP oder TCP wählen, auch nach einem NAT-Portwechsel.
Die Antwort erfolgt ausschließlich auf die aktuelle Anfrage und über denselben
Transport: UDP an deren Absender-IP:Port, HTTP im aktuellen Response. Der Server
sendet niemals selbstständig. Erst ein gültiger GCM-Tag aktualisiert die zuletzt
verwendeten Transport-/Endpoint-Metadaten.

Ein frisches Hello kann eine neue Session der provisionierten
MAC eröffnen und ersetzt die alte. READY ist noch kein Beweis des PSK-Besitzes;
erst das erste gültige Device-GCM-Paket bestätigt diesen. Die Spezifikation
verhindert keine Unterdrückung oder Störung von Sessionstarts.

Ein größerer Block wird in mehrere Datagramme geteilt:

| FragCode | Bedeutung |
|---|---|
| 0 | Vollständiger Einzelblock |
| 1 | Beginn eines neuen fragmentierten Blocks |
| 2 | Fortsetzung |
| 3 | Letztes Fragment |

Ein fragmentierter Block wird erst nach vollständiger Folge `1,2,…,3` an die
Payload-Verarbeitung übergeben. Innerhalb der Folge müssen die Counter
lückenlos sein. Kein Umsortieren, kein Replay-Fenster, keine
automatischen ACKs/NACKs. Authentifizierte Counter werden auch bei unbrauchbarer
Fragmentfolge verbraucht. Tag-, Richtungs-, ID- und Replayfehler verändern weder
RX-Counter noch Fragmentzusammenbau. Das Wire-Byte des Blocks steht nur am
Anfang des ersten Fragments; die Teile werden unverändert aneinandergefügt.
Bei längeren Antworten sendet der Server die Fragmente im Abstand von 2 ms.

## Persistente Gerätesession

![Zustände und Sessionende](server_sessions.svg)

Schlüssel, Counter und Fragmentzustand stehen in `session/current.json`
([Datenablage](Datenablage.md#sessioncurrentjson)); dadurch läuft HTTP ohne
dauerhaften Serverprozess.
**Das ist eine bewusste Abweichung von der Neustart-/Löschregel in Abschnitt 5
der Basisspezifikation:** Sessions überleben PHP-Worker-, Apache- und UDP-Neustarts
unter Beibehaltung aller Counter. Aktive Sessions haben standardmäßig keinen
zeitlichen Ablauf; Daten- und Countergrenzen gelten weiterhin.
Nach Restore eines Backups müssen `session/current.json`-Dateien vor Freigabe
der Anwendung entfernt werden; gespeicherte Schlüssel niemals mit älteren
Countern wieder aufnehmen. Ein neuer Sessionstart erzeugt immer neue X25519-Keys.

| Zustand | Bedeutung |
|---|---|
| READY | SRequest angenommen, SReply gesendet. Das erste gültige Gerätepaket muss innerhalb von 60 Sekunden eintreffen |
| ACTIVE | Das Gerät hat den Schlüsselbesitz bewiesen. Standardmäßig kein zeitlicher Ablauf |

Der letzte Transport bestimmt nicht die Lebensdauer einer Session. Ein neuer
Sessionstart ersetzt den gesamten vorherigen Gerätezustand. Ephemere private X25519-Schlüssel
und Shared Secrets werden nicht gespeichert und mit sodium_memzero freigegeben;
PHP kann nicht garantieren, dass sämtliche internen Kopien physisch gelöscht sind.

Pro Gerät schützt eine exklusive `flock`-Sperre beide Transporte. Nur lokale
Dateisysteme mit zuverlässigen Sperren und atomarem Rename verwenden, kein NFS.
Zustandsdateien werden synchronisiert und atomar ersetzt, bevor Antworten gesendet
werden. Der Sender reserviert den ganzen Counterbereich vor der Verschlüsselung;
ein Fehler nimmt die Reservierung nicht zurück, Lücken sind zulässig.

Eine Session endet durch einen neuen Sessionstart desselben Geräts, durch
Ablauf der Aktivierungsfrist, durch ein eingestelltes Zeitlimit
(`session_seconds`, zählt ab Sessionerzeugung, nicht ab letzter Aktivität),
durch das Datenbudget, durch das Fehlerlimit oder durch Löschen der Datei.
Beim automatischen Ablauf schreibt der Server `expired` ins Paketlog
([Betrieb](Betrieb.md#logs-lesen)).

**Interne Daten löschen** entfernt die Session samt Paketlogs. Pakete mit der
alten Session bleiben ohne Antwort und können unter **Verworfene Pakete** als
`missing_session` erscheinen. **Nach drei erfolglosen Sendeversuchen baut
das Gerät automatisch eine neue Session auf.**

## Grenzen

| Grenze | Vorgabe | Einstellung |
|---|---:|---|
| HTTP-UTX-Paket | 65536 Byte | `tcp_packet` |
| UDP-UTX-Paket | 800 Byte | `udp_packet` |
| Zusammengesetzter Block einschließlich Wire-Byte | 262144 Byte | `max_block` |
| Fragmente pro Block | 512 | `max_fragments` |
| Fragmentfrist ab erstem Fragment | 120 s | `fragment_seconds` |
| Nicht authentifizierte Session (READY) | 60 s | `pending_seconds` |
| Authentifizierte Session, zeitlicher Ablauf | keiner | `session_seconds` = 0 |
| Klartextbudget je Schlüssel, TX + RX | 16 MiB | `session_bytes` |
| Fehler je Session | 16 | `max_failures` |
| Counter je Richtung | 1 bis 268435455 | – |
| Antwort an ein Gerät | Blockgröße des Geräts + 10 % | `blocks` ([Betrieb](Betrieb.md#blockgrößen-je-gerät)) |

Der letzte 28-Bit-Counter bleibt gültig. Ein weiterer Sendewunsch beendet die
Session. Übergroße Pakete und Antworten werden nicht beantwortet bzw. nicht
erzeugt. Abgelaufene Sessions werden bei Zugriff abgewiesen; der UDP-Listener,
die Verwaltungsseite und `php sw/manage.php gc` entfernen abgelaufene
Schlüsseldateien.

## Fragmentfrist und langsame NB-IoT-Strecken

`fragment_seconds` begrenzt die gesamte UDP-Fragmentfolge ab dem ersten gültigen
Fragment, nicht den Abstand zwischen Paketen. Weitere Fragmente setzen die Uhr
nicht zurück. Standard sind 120 Sekunden; für besondere schlechte LTE-NB-/NB-IoT-Lagen
kann `sw/local.php` mit `'fragment_seconds' => 300` überschreiben.
Blockgröße, realer Durchsatz und Pausen müssen in diese Frist passen. Bei angenommenen
1 kB/s benötigt ein 200-kB-Block bereits etwa 200 Sekunden ohne zusätzliche Pausen.

Ein abgelaufener Block wird beim nächsten gültigen Datenpaket verworfen, ohne die
Session zu beenden oder Counter zurückzusetzen. Es gibt keinen eigenständigen
Aufräumtimer für Fragmente. Geräte-/Client-Antwortwartezeiten und die 60-Sekunden-
Aktivierungsfrist sind davon unabhängig. Der UDP-Listener muss Änderungen neu laden;
Antwortempfänger benötigen für große Rücksendungen ebenfalls passende Fristen.

## Antwort des Servers

Nach erfolgreicher GCM-Prüfung und vollständiger Fragmentzusammensetzung
speichert der Server den Empfangszustand und den Logeintrag und bestimmt dann
die Antwort auf den vollständigen Block:

1. Liegt für das Gerät ein sendebereiter [Auftrag](Betrieb.md#aufträge-an-ein-gerät)
   vor, ist er die Antwort: ein Dateiblock `g` oder ein Kommando `z`, jeweils
   mit `r`, wenn eine Bestätigung verlangt ist.
2. Sonst das Kommando der [eigenen Auswertung](Eigene_Auswertung.md), falls
   sie eines zurückgibt, als `z`.
3. Sonst die Serverzeit `t`.

Die Antwortteile beschreibt [Payloads des Loggers](Payload.md#antworten-des-servers).
Blöcke, die selbst mit einem Antwort-Byte beginnen (`t z r g a b c x`), und
leere Blöcke bleiben unbeantwortet. Ohne angeschlossene Auswertung
(`user_hook_url` = `null`) werden nur `S`, `F`, `D` und `G` beantwortet.

Eine kryptografisch gültige Anfrage verbraucht ihren Counter auch dann, wenn
keine Antwort entsteht. Eine Antwort, die nicht in die Grenzen passt, wird
nicht gesendet.

Bei eingeschaltetem Testmodus (`testmode_active`) beantwortet der Server die
Testbytes `@`, `A`, `B`, `C` aus dem
[UTX-Protokoll, Abschnitt 7](UTX_crypto.md#7-payload-und-testpakete) selbst;
zusätzlich kehrt `X` die folgenden Bytes um (`XHalloWelt` → `xtleWollaH`). Im
Betrieb ist der Testmodus aus, und diese Bytes gelangen wie alle anderen zur
eigenen Auswertung.
