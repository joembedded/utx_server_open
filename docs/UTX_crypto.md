# UTX V1.0.0 – Protokollspezifikation

## Übersicht und Idee

> **Ein Sensor soll messen, Daten übertragen und möglichst bald wieder schlafen.**
> UTX setzt genau dort an: mit einem kompakten binären Protokoll für verschlüsselte
> Kommunikation zwischen IoT-Gerät und Gegenstelle. Der Ablauf bleibt überschaubar,
> und die Anwendung bestimmt selbst, was ihre Daten bedeuten.
>
> **Ein Protokoll für lokale Bedienung und Serveranbindung.** Über BLE verbindet
> UTX das IoT-Gerät direkt mit einem lokalen Benutzer, etwa über dessen Browser
> oder App. Für die Serveranbindung nutzt es UDP oder TCP; dieser PHP-Server
> verwendet für TCP gewöhnliche HTTP(S)-Anfragen.
> Ein Gerät kann sogar innerhalb derselben Sitzung zwischen UDP und HTTP wechseln,
> ohne erneut einen Schlüssel auszuhandeln. Serverseitig genügen PHP mit den
> benötigten Kryptografie-Erweiterungen und für UDP ein kleiner Listener-Prozess.
> Ein zusätzlicher Nachrichtenbroker oder DTLS-Proxy ist dafür nicht erforderlich –
> auch eine passende LAMP-/WAMP-Installation kann die Gegenstelle übernehmen.
>
> **Kompakte Pakete auf einer bewährten kryptografischen Grundlage.** Für jede neue
> Sitzung erzeugen beide Seiten frische X25519-Schlüsselpaare. Gemeinsam mit dem
> individuellen Geräteschlüssel (PSK) wird daraus ein AES-128-Sitzungsschlüssel
> abgeleitet. AES-GCM verschlüsselt die Nutzdaten und erkennt Veränderungen;
> getrennte Richtungscounter weisen bereits akzeptierte Pakete als Wiederholungen
> ab. Im UDP-/TCP-Serverprofil benötigen Datenpakete dafür 28 Byte zusätzlich zur
> Payload; bei HTTP kommen vier Byte Längenrahmen hinzu, jeweils ohne den Overhead
> der darunterliegenden Netzwerkprotokolle.
>
> Der ephemere Schlüsselaustausch ermöglicht außerdem **Forward Secrecy**:
> Ein später bekannt gewordener PSK allein genügt nicht, um zuvor aufgezeichnete
> Sitzungen zu entschlüsseln. Voraussetzung sind frische Schlüsselpaare und das
> Löschen der privaten Austauschschlüssel; kompromittierte Endpunkte oder
> offengelegte Sitzungsschlüssel sind dadurch nicht geschützt.
>
> **Die eigenen Ideen bleiben im Mittelpunkt.** Messwerte senden, Konfigurationen
> abfragen oder Datenblöcke übertragen: Ein Wire-Byte kennzeichnet die gewünschte
> Auswertung. Eigene Kommandos können denselben Verschlüsselungs- und
> Fragmentierungsmechanismus nutzen wie die Testkommandos im User-Modul.
> Auch Dateitransfers oder Firmwareübertragungen lassen sich darauf aufbauen;
> deren Ablauf, Zuverlässigkeit und sichere Update-Prüfung muss die Anwendung
> ergänzen. Das Gerät gibt dabei den Takt vor: Der Server antwortet auf Anfragen
> und eröffnet keine eigene Verbindung zum Sensor.
>
> UTX hält damit den Paketvertrag bewusst klein und macht die Verarbeitung gut
> nachvollziehbar. Die Kryptografie sollte aus etablierten Bibliotheken kommen;
> sichere Schlüsselverwaltung, korrekte Counter und passende Betriebsgrenzen
> gehören zur Implementierung. Die Eigenschaften und Grenzen beschreibt
> [Abschnitt 8](#8-sicherheitsmodell-und-betriebsgrenzen).

**Zur Einordnung des Serverprofils:** Der PHP-Server speichert Sitzungsschlüssel
und Counter bewusst persistent; ein Stromausfall oder Neustart löscht sie daher
nicht automatisch. Eine aktive Sitzung kann ohne Zeitlimit bestehen, bleibt aber
an Daten- und Countergrenzen gebunden. Details stehen im
[Serverprofil](Serverprofil.md#persistente-gerätesession).

**V1.0.0 · Startversion · Status: festgelegt**

Es gilt Geräte-zuerst: Das Gerät eröffnet die Sitzung und sendet das erste
verschlüsselte Datenpaket. Der Server antwortet ausschließlich auf Anfragen.

UTX definiert einen transportunabhängigen Paketvertrag für verschlüsselte
Kommunikation zwischen einem Gerät und einem Peer. „Muss“ und „darf nicht“
bezeichnen verbindliche Anforderungen. Projektspezifische Angaben stehen in
Abschnitt 10.

> [!NOTE]
> Beide Endpunkte müssen auf V1.0.0 und dasselbe Transportprofil festgelegt
> sein. UTX überträgt keine Versionsnummer und handelt keine Version aus.

## 1. Begriffe und Rollen

| Begriff | Bedeutung |
|---|---|
| **Device** | Gerät; eröffnet die Sitzung mit einem frischen X25519-Schlüsselpaar. |
| **Peer** | Gegenstelle: Server oder Browser/App eines lokalen BLE-Benutzers; erzeugt ein frisches X25519-Schlüsselpaar. |
| **Request** | Device → Peer; Richtungsbit 0. |
| **Reply** | Peer → Device; Richtungsbit 1. |
| **MAC / Geräte-ID** | 8-Byte-Gerätekennung; weder Authentifizierungscode noch Bluetooth-Adresse. |
| **PSK** | Individueller geheimer Geräteschlüssel mit genau 16 Byte; als Hexstring 32 Zeichen. |
| **Block** | Zusammengehörende Anwendungsnutzlast in einem Paket oder einer Fragmentfolge. |
| **Fragment** | Eigenes UTX-Datenpaket mit eigenem Counter und GCM-Tag. |

Request und Reply bezeichnen feste kryptografische Richtungen, unabhängig von
den Transportrollen. Beide Richtungen haben getrennte Zähler.
ACKs und die Zuordnung von Anfragen zu Antworten werden auf **Payload-Ebene** geregelt.

Im UDP-/HTTP-Serverprofil löst ausschließlich das Gerät einen Austausch aus.
Der Server verarbeitet die Anfrage, sendet gegebenenfalls die Handlerantwort und
beendet die Bearbeitung. Er wartet nie auf eine Gerätebestätigung, hält keine
Verbindung dafür offen und sendet keine selbstständigen Nachforderungen oder
Wiederholungen. Eine weitere Geräteanfrage ist ein neuer Verarbeitungsvorgang.
READY- und Fragmentfristen begrenzen nur den gespeicherten Zustand; sie sind
keine blockierenden Empfangswartezeiten des Servers.

Device/Peer sind UTX-Rollen, keine Transportrollen wie BLE-GATT-Server/-Client.
**BLE verwendet dasselbe UTX-Protokoll** für eine lokale Punkt-zu-Punkt-Verbindung
zwischen IoT-Gerät und Benutzer. Schlüsselaustausch, Schlüsselableitung, AES-GCM,
Richtungsbits und Counterregeln sind dieselben wie bei der Serverkommunikation.

Der Unterschied im UTX-Paketaufbau ist die mitgesendete Geräte-ID:

- **BLE:** `SRequest` enthält die Geräte-ID zur Zuordnung des individuellen PSK.
  Danach identifiziert die Punkt-zu-Punkt-Verbindung das Gerät eindeutig;
  `SReply` und Datenpakete benötigen kein MAC-Feld. Die Geräte-ID wird nicht als
  zusätzlicher Eingang in die Schlüsselableitung verwendet, sondern wählt den PSK aus.
- **UDP-/TCP-Serverprofil:** Jedes Paket enthält in beiden Richtungen die Geräte-ID.
  Damit findet der Server die Gerätesession unabhängig von IP-Adresse, Port oder
  HTTP-Verbindung. Das Gerät kann innerhalb dieser Session zwischen UDP und HTTP wechseln.

Die lokale BLE-Sitzung gehört zur jeweiligen Gegenstelle; sie ist nicht automatisch
dieselbe Sitzung wie eine Verbindung zum entfernten Server. Die Transporthülle und
ihre Paketgrößen unterscheiden sich naturgemäß; Abschnitt 6 beschreibt diese Profile.

Mehrbyte-Zahlen im Header sind **Big Endian**. Die rohen 32-Byte-X25519-Schlüssel
verwenden die Codierung aus RFC 7748; ihre Bytes werden nicht umgedreht.
`||` bezeichnet die Verkettung von Bytes, `|` das bitweise ODER.

## 2. Paketformat

| Offset | Länge | Inhalt |
|---|---:|---|
| 0 | 4 Byte | Header: `reply_bit OR mac_bit OR (FragCode << 28) OR counter` |
| 4 | 0 oder 8 Byte | Geräte-ID, falls `mac_bit` gesetzt |
| 4 / 12 | variabel | Handshake-Public-Key oder verschlüsselte Nutzdaten |
| Paketende − 16 | 16 Byte | GCM-Tag, nur bei Datenpaketen |

```text
Bit          31           30           29       28       27 … 0
Feld         Reply        mitMAC       Frag1    Frag0    Frame-Counter
Maske        0x80000000   0x40000000   0x30000000        0x0fffffff

REPLY_MASK   = 0x80000000
MAC_MASK     = 0x40000000
FRAG_MASK    = 0x30000000
COUNTER_MASK = 0x0fffffff
FragCode     = (wire >> 28) & 0x03
counter      = wire & COUNTER_MASK
```

Reply, mitMAC, Frag1 und Frag0 stehen in den Bits 7 bis 4 des ersten
übertragenen Bytes. Vor dem Packen müssen FragCode und Counter auf ihren
Wertebereich geprüft werden; Maskieren darf ungültige Eingaben nicht kaschieren.

| FragCode | Frag1:Frag0 | Bedeutung |
|---:|:---:|---|
| 0 | 00 | Vollständiger, unfragmentierter Block |
| 1 | 01 | Erstes Fragment |
| 2 | 10 | Fortsetzungsfragment |
| 3 | 11 | Letztes Fragment |

Eine Fragmentfolge lautet `1, 3` oder `1, 2, …, 2, 3`.
**Counter 0 ist ausschließlich für den Handshake reserviert; dabei gilt FragCode 0.**
Datenzähler reichen von 1 bis `0x0fffffff` (268 435 455).
Es gibt weder Padding noch ein implizites NUL am Paketende.

Die daraus folgenden Größen gelten ohne die jeweilige äußere Transporthülle:

| Paket | BLE, lokale P2P-Verbindung | UDP-/TCP-Serverprofil |
|---|---:|---:|
| SRequest | 44 Byte, mit Geräte-ID | 44 Byte, mit Geräte-ID |
| SReply | 36 Byte, ohne Geräte-ID | 44 Byte, mit Geräte-ID |
| Datenpaket mit N Payload-Bytes | N + 20 Byte | N + 28 Byte |

## 3. Schlüsselaustausch

Der Geräte-zuerst-Ablauf verwendet für BLE und Serveranbindung denselben
Schlüsselaustausch. Bei BLE ist der Peer der Browser bzw. die App des lokalen
Benutzers, bei UDP/HTTP der Server. Konkrete Fristen legt das jeweilige Profil fest;
Transporthüllen und Fragmentierungsregeln stehen in Abschnitt 6.

1. Der Transport eröffnet eine neue Sitzung. Das Device verwirft den vorherigen
   Sitzungszustand und erzeugt einen ephemeren privaten X25519-Schlüssel aus
   einer kryptografisch sicheren Zufallsquelle.
2. Das Device sendet `SRequest` (Handshake-Anfrage). Der Peer prüft Format und Länge, ordnet der
   Geräte-ID ihren PSK zu und erzeugt unabhängig sein ephemeres Schlüsselpaar.
3. Der Peer antwortet ausschließlich mit `SReply`, seinem öffentlichen Schlüssel. Beide berechnen X25519 und
   leiten den Sitzungsschlüssel ab. Ein ausschließlich aus Nullbytes bestehendes
   X25519-Ergebnis muss zum Abbruch führen. Private ephemere Schlüssel und
   Shared-Secret werden nach der Ableitung gelöscht.
4. Die Sitzung ist **READY**, aber noch nicht authentifiziert. Beide Datenzähler
   sind 0. Der Peer sendet **kein** zusätzliches Aktivierungspaket. Das Device muss
   innerhalb der Aktivierungsfrist sein erstes GCM-geschütztes Request-Paket
   senden (`Data2Server` im Serverlog). Im UDP-/HTTP-Serverprofil beträgt die Frist
   60 Sekunden ab Annahme von `SRequest`; maßgeblich ist der rechtzeitige Empfang
   beim Server.
5. Der erste gültige GCM-Tag des Device aktiviert die Sitzung beim Peer und
   bestätigt den Schlüsselbesitz. Regulär beginnt der Device-Sendezähler bei 1;
   für Paketverlust und Counterlücken gelten die Regeln aus Abschnitt 5.
   Die Aktivierung erfolgt auch bei `@`, das ausdrücklich keine Antwort auslöst.
6. Nur falls die Payload eine Antwort verlangt, sendet der Peer ein Reply-Paket
   (`Server2Data` im Serverlog). Sein erster Datenzähler ist ebenfalls 1,
   unabhängig vom Anfragecounter.
   Erst eine gültige verschlüsselte Antwort bestätigt dem Device den Schlüsselbesitz
   des Peer. Ohne Antwort kann das Device den Empfang seiner Daten nicht feststellen.

Der Server initiiert keine Verbindung und sendet keine Daten von sich aus.
Jede Serverantwort folgt auf ein eingehendes Paket; Fragmentantworten sind mehrere
Pakete derselben angeforderten Antwort. Die Payload legt fest, ob eine Antwort nötig ist.

```text
SRequest  Device → Peer   44 Byte   40 00 00 00 || device_id[8] || epk_device[32]
wenn ohne MAC (z.B. BLE)
SReply    Peer → Device   36 Byte   80 00 00 00 || epk_peer[32]
oder wenn mit MAC (UDP oder TCP)
SReply    Peer → Device   44 Byte   C0 00 00 00 || device_id[8] || epk_peer[32]

```

Beide Handshake-Pakete sind unverschlüsselt und enthalten keinen GCM-Tag.
Ein wiederholter identischer Counter-0-Handshake wird verworfen, auch nach
Transportwechsel. Ein neuer Schlüsselaustausch mit frischem ephemerem Schlüssel
ersetzt die bisherige Session; ein Transportwechsel allein startet keine neue.
Die Geräte-ID im `SRequest` dient bei BLE und Serveranbindung zur PSK-Auswahl.
Bei UDP/TCP ist die MAC auch in SReply und allen Datenpaketen Pflicht;
bei BLE entfällt sie nach SRequest.

### Schlüsselableitung und PSK

```text
Z   = X25519(local_private, remote_public)       // 32 Byte
PRK = HKDF-Extract-SHA256(salt = PSK[16], IKM = Z[32])
K   = HKDF-Expand-SHA256(PRK, info = 75 74 78, L = 16)
```

`info` enthält genau die drei ASCII-Bytes `utx`, ohne NUL oder weitere Felder.
PSK und Shared-Secret werden nicht zusätzlich gehasht. Das Ergebnis ist der
gemeinsame **AES-128-Sitzungsschlüssel** für beide Richtungen.

> [!IMPORTANT]
> Der Hersteller muss pro Gerät einen individuellen PSK aus einem
> ordnungsgemäßen TRNG-Verfahren erzeugen: genau 16 zufällige Bytes, sicher
> provisioniert und der Geräte-ID fest zugeordnet. Benutzerpasswörter sind
> nicht zulässig. Fehlende oder ungültige PSKs müssen im Produktionsbetrieb
> zum Abbruch führen; unbekannte Geräte dürfen nicht über einen universellen
> PSK automatisch provisioniert werden.

## 4. AES-128-GCM

Für jedes Datenpaket gilt:

```text
wire       = reply_bit | mac_bit | (FragCode << 28) | counter
header     = BE32(wire)
AAD        = header || (device_id[8], falls mac_bit gesetzt)
nonce      = 00 00 00 00 00 00 00 00 || BE32(wire & 0x8fffffff)
ciphertext || tag = AES-128-GCM(K, nonce, plaintext, AAD, tag_length=16)
packet     = AAD || ciphertext || tag
```

Die Nonce hat **12 Byte (96 Bit)** und enthält nur Richtung und Counter;
MAC- und Fragmentbits sind ausgeschlossen. Der vollständige Header und die
optionale Geräte-ID bleiben im AAD und sind damit authentifiziert, aber sichtbar.
Nur die Nutzdaten sind verschlüsselt. Jedes Fragment erhält einen eigenen Tag.

| Richtung, Counter 1 | Nonce, unabhängig von MAC und FragCode |
|---|---|
| Device → Peer | `000000000000000000000001` |
| Peer → Device | `000000000000000080000001` |

> [!CAUTION]
> Unter demselben Sitzungsschlüssel darf ein Richtungszähler niemals erneut
> zum Verschlüsseln verwendet werden – auch nicht mit anderen Nutzdaten,
> MAC- oder Fragmentbits. Zähler gehören zur Richtung, nicht zum Block.

Bei ungültigem Tag darf kein Klartext an die Anwendung gelangen.
Ein bereits verschlüsseltes Paket darf nicht nachträglich in mehrere
UTX-Pakete zerlegt werden; fragmentiert wird der Klartext vor der Verschlüsselung.

## 5. Zähler und Sitzungsverwaltung

- Jede Sitzung besitzt eigene Schlüssel, Zustände sowie `tx_last` und `rx_last`,
  anfangs beide 0. Sitzungszugriffe müssen serialisiert werden.
- **TX:** Zähler vor der Verschlüsselung erhöhen. Der Wert bleibt auch bei
  Verschlüsselungs- oder Übertragungsfehlern verbraucht; ein Retry erhält einen
  neuen Counter. Fragmente eines Blocks verwenden aufeinanderfolgende Counter.
- **RX:** Paketlänge, unterstützten FragCode, Gegenrichtung, optionale Geräte-ID
  und `counter > rx_last` prüfen, anschließend den GCM-Tag. Die mitgesendete ID
  muss zur Sitzung passen. Fehler verändern weder RX-Zähler noch Fragmentzustand.
- Erst nach gültigem Tag wird `rx_last` aktualisiert. Auch eine anschließend
  unbrauchbare Fragmentfolge verbraucht den authentifizierten Counter.
  Zählerlücken sind für eigenständige Blöcke erlaubt, unterbrechen aber eine
  Fragmentfolge. Es gibt kein Replay-Fenster und kein Umsortieren verspäteter Pakete.
- `0x0fffffff` ist als letzter Datenzähler gültig. Der nächste Sendewunsch
  beendet die Sitzung; ein Überlauf ist verboten. In einer ausgeschöpften
  Empfangsrichtung wird kein weiteres Datenpaket akzeptiert. Reicht der
  Zählervorrat nicht für einen ganzen Block, muss vorher eine neue Sitzung beginnen.
- Disconnect, ein konfigurierter Sitzungs-Timeout, Neustart und Schlüsselwechsel löschen Schlüssel
  und Zähler. Sitzungsschlüssel dürfen nicht wiederaufgenommen werden.
  Ein Block-Timeout verwirft nur den Fragmentzustand, niemals den Sitzungszähler.
- Für das UDP-/HTTP-Serverprofil gilt: READY verfällt nach 60 Sekunden; eine
  aktivierte Session hat standardmäßig keinen zeitlichen Ablauf. Sie ist dennoch
  nicht unbegrenzt verwendbar: Counter-/Datenlimits, neuer Sessionaufbau und
  explizites Verwerfen beenden sie. Persistenz-Ausnahmen beschreibt das Serverprofil.
- Fehlerpakete werden verworfen. Keine unverschlüsselten Fehlermeldungen mit
  Klartextdetails senden. Antworten aus einer beendeten Sitzung dürfen nicht
  in eine neue Sitzung gelangen.

> [!NOTE]
> UTX schützt die Vertraulichkeit und Integrität der Pakete und weist Replays
> bereits akzeptierter Pakete ab. Zustellung, ACKs, Wiederholung und Idempotenz regelt die Payload-Ebene.
> Ein wiederholtes Kommando mit neuem gültigem Counter ist kein kryptografisches Replay.

## 6. Transportprofile und Fragmentierung

| Transport | Paketgrenze | Fragmentierung |
|---|---|---|
| BLE | Eine ATT-Write/Notification enthält genau ein UTX-Paket. | Nur FragCode 0; andere Werte verwerfen. |
| UDP | Ein Datagramm enthält genau ein UTX-Paket. | FragCode 0 oder eine vollständige Folge `1, …, 3`. |
| TCP | Längenrahmung außerhalb von UTX erforderlich. | Nur FragCode 0; andere Werte verwerfen. |

Die Profile legen die äußere Übertragung und zulässige Paketgrößen fest;
sie verwenden denselben UTX-Header und dieselben kryptografischen Regeln.
Bei BLE ordnet die lokale Verbindung die Pakete ihrer Sitzung zu.

Das Transportprofil muss eine maximale Paketlänge festlegen, die vor einer
Speicherreservierung geprüft wird. Im Serverprofil gibt es pro Geräte-ID eine aktuelle
Session, die über UDP und TCP gemeinsam verwendet wird. Ein anderer Endpoint
oder Transport ändert weder Schlüssel noch Counter. UTX-Datenpakete enthalten
keine Session-ID; Pakete mit einem ersetzten Schlüssel scheitern an der Tag-Prüfung.
Antworten werden ausschließlich durch Anfragen ausgelöst und über deren Transport
zurückgesendet, bei UDP an den Absender des aktuellen Datagramms.

### UDP: Empfang ohne Umsortierung

Passt ein Block in die vereinbarte Datagramm-Nutzlastgrenze, gilt FragCode 0.
Andernfalls wird der Klartext in eine Folge separat verschlüsselter Fragmente
zerlegt. Pro Sitzung und Richtung kann ein fragmentierter Block laufen;
andere Blöcke dürfen nicht in seine Folge eingeschoben werden.

Nach erfolgreicher Paketprüfung und Aktualisierung von `rx_last` gilt:

| Laufender Block? | FragCode | Verarbeitung |
|:---:|:---:|---|
| Nein | 0 | Vollständigen Block an die Anwendung geben. |
| Nein | 1 | Block beginnen; Fragmentcounter merken. |
| Nein | 2 oder 3 | Nutzlast verwerfen: Blockanfang fehlt. |
| Ja | 0 | Unvollständigen Block verwerfen; neuen vollständigen Block verarbeiten. |
| Ja | 1 | Unvollständigen Block verwerfen; neuen Block beginnen. |
| Ja | 2 oder 3 | Nur bei `counter == letzter_fragmentcounter + 1` anhängen; sonst Block und aktuelle Nutzlast verwerfen. |

FragCode 2 aktualisiert den letzten Fragmentcounter. Ein gültiges Fragment 3
schließt den Block ab und beendet den Fragmentzustand. Nur FragCode 0 oder
eine vollständig empfangene Folge bis FragCode 3 liefern einen vollständigen
Anwendungsblock. FragCode 1 und 2 werden gesammelt; sie lösen für sich keine
Verarbeitung eines vollständigen Blocks aus. Teilfolgen dürfen keine
irreversiblen Wirkungen eines vollständigen Kommandos auslösen.

Beim Zusammensetzen der C-Testantwort aus Abschnitt 7 werden die Grenzen der
authentifizierten Fragmente für die dort beschriebene Payload-Auswertung
benötigt.

Anzahl, Gesamtgröße und Wartezeit der Fragmente müssen begrenzt werden.
Bei Überschreitung wird der Block verworfen, ohne `rx_last` zurückzusetzen.
Konkrete Werte legt das Transport-/Anwendungsprofil fest.

> **Beispiel:** Gesendet werden `(Counter, FragCode)` als `(10, 1)`, `(11, 2)`,
> `(12, 3)`. Empfang `10, 11, 12` ergibt einen vollständigen Block.
> Bei `10, 12, 11` verwirft 12 den Block wegen der Lücke; 11 ist danach veraltet.

### Verlust, ACKs und Wiederholung

UDP-Pakete können verloren gehen oder in anderer Reihenfolge eintreffen;
UTX sortiert sie nicht nachträglich. Ein letztes Fragment allein beweist keine
Vollständigkeit. Ein fehlendes Ende wird über das Zeitlimit oder einen neuen
Blockanfang erkannt. Der Verlust eines ganzen Blocks ist ohne zusätzliche
Payload-Information nicht immer erkennbar.

**ACKs werden auf Payload-Ebene geregelt.** Aus einem FragCode folgt keine
Antwortpflicht. UTX definiert weder ACK-/NACK-Formate noch automatische
Nachforderungen.

Die Anwendung kann fehlende Blöcke oder Bereiche über eindeutige Kennungen
nachfordern, etwa Block-ID oder Dateioffset. Anforderungen und Antworten werden
als reguläre UTX-Nutzdaten authentifiziert. Wiederholte Daten bilden mit
**neuen Countern** einen eigenständigen Block (`0` oder `1, …, 3`); sie werden
nicht in eine verworfene Fragmentfolge eingesetzt. Nachforderbare Daten muss
die Anwendung vorhalten oder neu erzeugen können.

Im UDP-/HTTP-Serverprofil geht auch eine Nachforderung vom Gerät aus. Der Server
beantwortet sie im aktuellen Austausch; er startet dafür weder einen Timer noch
einen eigenen Versandauftrag und erwartet keine anschließende Gerätebestätigung.

## 7. Payload und Testpakete

Die Payload eines UTX-Datenpakets beginnt immer mit einem **Payload-Wire-Byte**.
Dieses Byte bestimmt die Bedeutung und Verarbeitung aller folgenden Bytes.
Es gehört zum verschlüsselten, authentifizierten Klartext; der UTX-Header und
die Handshake-Public-Keys sind keine Payload-Wire-Bytes.

```text
plaintext = payload_wire_byte[1] || payload_data
```

Die folgenden Wire-Bytes dienen ausschließlich der Protokollentwicklung und
Funktionsprüfung. Sie haben keine fachliche Wirkung auf die Geräteanwendung.
Testantworten werden wie alle Nutzdaten verschlüsselt und erhalten eigene
Counter in der Gegenrichtung. Die feste Request-/Reply-Richtung bleibt bestehen.

| Wire-Byte | Bedeutung | Antwort-Payload |
|---|---|---|
| `0x40` (`@`) | Nachfolgende Bytes sind beliebige Testdaten und werden ignoriert. | Keine Antwort. |
| `0x41` (`A`) | Bestätigungstest. | Genau ein Byte: `0x61` (`a`). |
| `0x42` (`B`) | Echo-Test. | `0x62` (`b`), gefolgt von sämtlichen Bytes nach dem Anfrage-Wire-Byte, unverändert und in gleicher Reihenfolge. |
| `0x43` (`C`) | Längen- und Fragmentierungstest; die nachfolgende ASCII-Dezimalzahl gibt die gewünschte Anzahl der Antwort-Datenbytes an, beispielsweise `C100`. | `0x63` (`c`) gefolgt von der angeforderten Anzahl Datenbytes. |

```text
Anfrage (Klartext)   Antwort (Klartext)
@Test               —
A                   a
BTest               bTest
C5                  cABCDE
C5 Testtext         cABCDE
C100                cABCDEFGHIJKLMNOPQRSTUVWXYZABCDEFGHIJKLMNOPQRSTUVWXYZABCDEFGHIJKLMNOPQRSTUVWXYZABCDEFGHIJKLMNOPQRSTUV
```

Nach der Dezimalzahl darf optional ASCII-Whitespace (Leerzeichen, Tab, CR, LF,
VT oder FF) mit beliebigen Dummy-Daten folgen, beispielsweise
`C100 Testtextbeliebiglang`. Diese Daten vergrößern die Anfrage, werden aber für
die Antworterzeugung ignoriert. Die Zahl bestimmt weiterhin allein die Anzahl
der Antwort-Datenbytes. Ohne Whitespace ist ein Zusatz ungültig (`C100Test`).
Der Zusatz darf leer sein, weitere Zeilen oder Binärbytes enthalten; die
Paket-, Block- und Sessiongrenzen gelten auch für diese Testdaten.

Die Datenbytes bestehen aus ASCII-Großbuchstaben `A` bis `Z`, die ab `A`
fortlaufend wiederholt werden. Das Muster läuft über Fragmentgrenzen hinweg
weiter. Eine unfragmentierte Antwort beginnt mit genau einem `c`; bei TCP
erfolgt sie als einzelner Block mit FragCode 0.

Bei UDP wird eine Antwort, die nicht in die Paketgrenze passt, wie jeder andere
Block in eine Folge mit FragCode `1, …, 3` zerlegt: das `c` steht nur am Anfang
des ersten Fragments, Folgefragmente tragen keine eigene Kennzeichnung und
enthalten nur ihren Teil der Datenbytes. Die Folge muss die Counter- und
Vollständigkeitsregeln aus Abschnitt 6 erfüllen; die Payload-Auswertung fügt
die Fragmente unverändert aneinander.
Beispiel für `C5` mit zwei Fragmenten: `cABC`, `DE` → `cABCDE`.
Erst nach vollständigem Empfang darf die Antwort als vollständiger Block
verarbeitet werden.

`0x61`, `0x62` und `0x63` kennzeichnen Testantworten und lösen keine weitere
Testantwort aus. Bestätigungen wie `A → a` sind **Payload-Regeln**; aus den
UTX-Fragmentbits ergibt sich weiterhin keine Antwortpflicht.

### BLE-spezifische Anwendungsbelegungen

Für die lokale Bedienung über BLE sind zusätzlich anwendungsspezifische
Payload-Kommandos belegt. Sie verwenden denselben verschlüsselten Payload-Bereich
und verändern weder Schlüsselaustausch noch Header, Counter oder GCM-Verarbeitung.
Solche Belegungen gehören zum jeweiligen Anwendungsprofil und sind für einen
UTX-Server nur relevant, wenn er dieselben Funktionen anbieten soll.

Bei eigenen Kommandos sollten BLE- und Serverentwickler die bereits belegten
Wire-Bytes gemeinsam abstimmen, damit dieselben Bytes nicht unbeabsichtigt
unterschiedliche Bedeutungen erhalten. Die konkreten BLE-Kommandobelegungen sind
hier nicht festgelegt; die Tabelle dieses Abschnitts beschreibt die gemeinsamen
Protokolltests und ist kein vollständiges Verzeichnis aller Anwendungskommandos.
Die Anwendungs-Payloads des IoT-Loggers gegenüber dem Server beschreibt
[Payload.md](Payload.md).

## 8. Sicherheitsmodell und Betriebsgrenzen

UTX authentifiziert den Besitz des gerätespezifischen PSK. Jeder Besitzer
dieses PSK kann beide Rollen nachahmen; individuelle Benutzerrechte sind
Aufgabe der Anwendung. Frische ephemere Schlüssel und deren Löschung ermöglichen
Forward Secrecy gegen eine spätere Offenlegung allein des PSK, sofern die
Endpunkte und Sitzungsschlüssel nicht kompromittiert sind.

- **Handshake-Kontext:** Geräte-ID, Public Keys, Rollen und Version sind nicht
  als Transcript in die KDF eingebunden. Die Geräte-ID im SRequest ist ungeschützt; deshalb
  sind individuelle PSKs und die feste ID→PSK-Zuordnung zwingend. Bei gemeinsamem
  PSK könnte ein Vermittler die Geräte-ID im SRequest ändern und Pakete ohne ID-Feld einer
  falschen Identität zuordnen. Kontextbindung behandeln
  [RFC 7748 §7](https://www.rfc-editor.org/rfc/rfc7748.html#section-7) und
  [RFC 5869 §3.2](https://www.rfc-editor.org/rfc/rfc5869.html#section-3.2).
- **Schlüsselqualität:** UTX ist kein Passwortprotokoll (PAKE). Wer ein eigenes
  DH-Ergebnis und ein zugehöriges GCM-Paket kennt, kann PSK-Kandidaten offline
  prüfen. Deshalb sind zufällige 128-Bit-PSKs erforderlich.
- **Betriebslimits:** Paketgröße, Datenmenge je Schlüssel, Aktivierungsfrist und
  Authentifizierungsfehlversuche müssen begrenzt werden. Ein zusätzliches Zeitlimit
  für aktivierte Sitzungen ist konfigurierbar. Der 28-Bit-Counter und
  ein 128-Bit-Tag allein ergeben keine pauschale Sicherheitsgarantie;
  siehe [NIST SP 800-38D, Anhang B](https://nvlpubs.nist.gov/nistpubs/Legacy/SP/nistspecialpublication800-38d.pdf).
- **Endpunkte:** Zufallsquellen, Schlüsselspeicher, Debugzugänge, Server und
  Browsercode müssen geschützt sein. Sichere Firmwareupdates und geheime
  Produktions-Signierschlüssel sind unabhängig von UTX erforderlich.
- **Sichtbarkeit und Verfügbarkeit:** Geräte-ID, Paketlängen und Zeitverhalten
  bleiben sichtbar. UTX schützt nicht gegen Funkstörung, Paketunterdrückung
  oder Ressourcenerschöpfung. Zertifikate und automatische Schlüsselrotation
  während einer Verbindung sind nicht Bestandteil des Protokolls.

> [!IMPORTANT]
> Dies ist eine Protokolldefinition, keine formale Sicherheitsanalyse oder
> Freigabe für sicherheitskritische Anwendungen. Konkrete Betriebslimits und
> die serverseitige Sitzungsverwaltung müssen im jeweiligen Einsatzprofil
> festgelegt und geprüft werden.

## 9. Deterministische Testvektoren

Alle Werte stehen maschinenlesbar in [utx-vectors.json](utx-vectors.json).
Die X25519-Testschlüssel stammen aus
[RFC 7748 §6.1](https://www.rfc-editor.org/rfc/rfc7748.html#section-6.1).
Sie sind **öffentliche Testdaten und dürfen nicht produktiv verwendet werden**.

Die Vektoren prüfen die kryptografische Paketverarbeitung mit vorgegebenen
Klartextbytes. Sie definieren keine Payload-Kommandos; insbesondere sind die
einzelnen Klartexte `A`, `B` und `C` der Fragmentvektoren keine Testanfragen
nach Abschnitt 7.

<details>
<summary>Basiswerte und bytegenaue Pakete</summary>

```text
device_private = 77076d0a7318a57d3c16c17251b26645df4c2f87ebc0992ab177fba51db92c2a
device_public  = 8520f0098930a754748b7ddcb43ef75a0dbf3a0d26381af4eba4a98eaa9b4e6a
peer_private   = 5dab087e624a8a4b79e17f8b83800ee66f3bb1292618b6fd1c2f8b27ff88e0eb
peer_public    = de9edb7d7b7dc1b4d35b61c2ece435373f8343c85b78674dadfc7e146f882b4f
PSK            = 000102030405060708090a0b0c0d0e0f
device_id      = 0123456789abcdef
Z              = 4a5d9d5ba4ce2de1728e3bf480350f25e07e21c947d19e3376f09b3c1e161742
K              = 73ed566c41347a1fe6528e50673f4fb3
```

Pakete als `header [device_id] ciphertext tag`; Leerzeichen werden nicht übertragen.

```text
# Peer → Device, Counter 1, ohne MAC, Klartext "info" (ohne Zeilenende)
80000001 fed0c0e5 c03109d7be75417b1c4aefef533d12e3
# Device → Peer, Counter 1, ohne MAC, Klartext "OK\n"
00000001 59d9c8 fec1c1e58253ac3445d3fb12ce372884
# Peer → Device, Counter 2, mit MAC, Klartext "file dir"
c0000002 0123456789abcdef a6dc867b2372c64d 4769d868c52ec21771c88b74619c2fef

# Device → Peer, ohne MAC: fragmentierter Block "ABC"
# Counter 3, FragCode 1, Klartext "A"
10000003 86 9414a4493c37a32aab45c501698ec3fb
# Counter 4, FragCode 2, Klartext "B"
20000004 87 248742b3c831cf127deb062ac67d6058
# Counter 5, FragCode 3, Klartext "C"
30000005 36 ae09e9c7ac04b49927feb7034e9c0bb0

# Separater Grenzwertfall: Device → Peer, ohne MAC,
# Counter 0x0fffffff, FragCode 0, Klartext "end"
0fffffff a10546 8ad2ffc3b082823453ab591ac2b26673
```

Die Nonces der drei Fragmente und des Grenzwertfalls lauten:

```text
000000000000000000000003
000000000000000000000004
000000000000000000000005
00000000000000000fffffff
```

</details>

## 10. Serverimplementierung

Dieses Paket enthält einen PHP-Server für UDP und HTTP(S)/TCP. Beide
Transporte verwenden dieselbe Sessionverwaltung und kryptografische Verarbeitung.
Die Geräte-ID ist in beiden Richtungen Pflicht. Pro Geräte-ID wird genau eine
aktuelle Session mit unabhängigen Sende- und Empfangscountern gespeichert.

### Quelltexte und Erweiterungen

- [`utx.php`](../utx_server/utx.php) verarbeitet HTTP-Anfragen mit Längenrahmung.
- [`udp_server.php`](../utx_server/sw/udp_server.php) empfängt und beantwortet UDP-Datagramme.
- [`Server.php`](../utx_server/sw/Server.php) verbindet Sessionverwaltung, Auswertung und Logs.
- [`Protocol.php`](../utx_server/sw/Protocol.php) implementiert Kryptografie,
  Fragmentierung und allgemeine Antwortlimits, unabhängig von Anwendungskommandos.
- [`Store.php`](../utx_server/sw/Store.php) übernimmt persistente Zustände und Dateisperren.
- [`userhandle.php`](../utx_server/sw/userhandle.php) bearbeitet die optionalen
  Testkommandos aus Abschnitt 7 lokal und leitet weitere Anfragen an den
  [User-Webhook](Eigene_Auswertung.md) weiter. Alle Antworten
  nutzen denselben Verschlüsselungs- und Logpfad.

Das Serverprofil legt Aktivierungsfrist, Fragmentfrist, Größen- und Datenlimits
sowie die persistente Speicherung von Sitzungsschlüsseln und Countern fest.
Diese Implementierungsdetails stehen im [Serverprofil](Serverprofil.md).
Einrichtung und Bedienung beschreiben [Installation](Installation.md) und
[Betrieb](Betrieb.md), eigene Auswertungen
[Eigene_Auswertung.md](Eigene_Auswertung.md).

## 11. Kryptografische Referenzen

- [RFC 7748](https://www.rfc-editor.org/rfc/rfc7748.html): X25519 und Schlüsselcodierung.
- [RFC 5869](https://www.rfc-editor.org/rfc/rfc5869.html): HKDF-Extract und HKDF-Expand mit SHA-256.
- [NIST SP 800-38D](https://csrc.nist.gov/pubs/sp/800/38/d/final): AES-GCM mit AAD.

Rollen, Header, Counter, Noncebelegung und Transportprofile definiert UTX.
Änderungen am Paketvertrag erfordern eine neue Protokollversion.
