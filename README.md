# UTX-Server

**UTX** steht für **U**DP, **T**CP und e**X**change. Mit diesem freien,
quelloffenen Protokoll können Deine IoT-Sensoren jahrelang mit einer Batterie
messen und ihre Daten verschlüsselt und gegen Manipulation geschützt in die
Cloud übertragen.

**[Schnellstart](#schnellstart)** · [Auswertung](#der-user-teil) ·
[Aufträge](#aufträge-an-das-gerät) · [SCADA](#vom-messwert-zur-fernsteuerung) ·
[Hardware & BLE](#referenzhardware-und-ble) ·
[Paketformat](#ein-paket-in-zahlen) · [Sicherheit](#sicherheit-vom-gerät-bis-zum-kern) ·
[MQTT & CoAP](#warum-utx-statt-mqtt-oder-coap) · [Dokumentation](#dokumentation)

![Der IoT-Logger sendet Messwerte über den UTX-Kern an den Webhook und erhält die Uhrzeit oder einen Auftrag zurück.](assets/utx-system.svg)

**[UDP oder TCP (HTTP)](#udp-oder-tcp)** für die Cloud · **BLE** vor Ort · [MIT-Lizenz](LICENSE)

Stell Dir einen Pegelsensor an einem abgelegenen Bach vor. Alle paar Minuten
misst er den Wasserstand. Mehrmals täglich weckt er kurz sein LTE-Modem auf
und sendet die neuen Werte. Dazwischen bleibt das Modem im Netz eingebucht
und verbraucht im Schlaf fast keine Energie. Für eine einzelne Messung reichen
oft wenige Byte an Nutzdaten.

**Der Austausch ist bidirektional.** Steigt der Pegel, kannst Du in der Cloud
ein kürzeres Messintervall vorgeben. Der Sensor erhält den Auftrag mit der
Antwort auf seine nächste Meldung. Danach schläft er wieder. Gehen unterwegs
Messwerte verloren, kannst Du die fehlenden Daten gezielt nachfordern.

## Sicherheit bei höchster Effizienz

**X25519, HKDF-SHA-256 und AES-128-GCM** sind kryptografische Bausteine,
die auch bei DTLS 1.3 zum Einsatz kommen. UTX nutzt sie für die Kommunikation
über UDP, TCP (HTTP) und Bluetooth Low Energy (BLE).

Jedes Gerät hat einen individuellen Schlüssel. Authentifizierte Verschlüsselung,
Replay-Schutz und Perfect Forward Secrecy gehören fest zum Protokoll.
Eine zusätzliche TLS- oder DTLS-Schicht wie bei MQTT oder CoAP entfällt.

- **Schlüsselaustausch mit dem Server** – zwei Pakete zu je **44 Byte**
- **Zusatz pro verschlüsseltem Datenpaket** – **28 Byte** bei UDP und **20 Byte** bei BLE

[Aufbau eines Datenpakets](#ein-paket-in-zahlen) ·
[Schlüsselaustausch und Verschlüsselung](#sicherheit-vom-gerät-bis-zum-kern) ·
[Vergleich mit MQTT und CoAP](#warum-utx-statt-mqtt-oder-coap)

## Kurze Funkkontakte, lange Batterielaufzeit

UTX beruht auf der Idee, das Dateisystem [JESFS](https://github.com/joembedded/JesFs)
des Sensors **schrittweise zu spiegeln**. Der Logger hängt neue Messungen an
`data.utd` an und sendet nur die neuen Dateibereiche. Anhand von Dateiname und
Byteposition kannst Du die Abschnitte in Deiner Anwendung zusammensetzen und
Lücken gezielt nachfordern. Auf dem Rückweg kannst Du Einstellungen oder
Firmware aufs Gerät übertragen.

### Wie lange hält die Batterie?

Bleibt ein Sensor ständig im
[WLAN angemeldet](https://docs.espressif.com/projects/esp-idf/en/stable/esp32/api-guides/low-power-mode/low-power-mode-wifi.html),
kann schon der Stromverbrauch zwischen den Sendungen die Laufzeit auf wenige
Tage begrenzen. Mit **LTE-M oder NB-IoT** und langen Schlafphasen im
[Power Saving Mode](https://www.telit.com/resources/whitepapers/designing-cellular-iot-devices-for-battery-life/)
sind auch bei mehreren kurzen Übertragungen pro Tag viele Jahre möglich.

| Funkverbindung | Mittlerer Strom | Laufzeit bei 2.500 mAh |
| --- | ---: | ---: |
| WLAN | 20 mA | **rund 5 Tage** |
| UTX über LTE/4G | < 50 µA | **rund 6 Jahre** |

> [!NOTE]
> Die Rechenbeispiele gelten für das gesamte Gerät einschließlich Messungen
> und Funk. Die tatsächliche Laufzeit hängt vor allem von der Netzabdeckung,
> der Sendehäufigkeit und dem Ruhestrom ab.

Auch WLAN kann im Schlaf Strom sparen. Bei langen Schlafphasen bietet
LTE/4G für IoT besonders niedrigen Stromverbrauch und eine breite Netzabdeckung.
Selbst über Satellit (LTE-NTN) sind mehrjährige Laufzeiten möglich.

## Schnellstart

### Ohne Hardware im Playground testen

1. Öffne den [Dateidecoder](playground/utx_file_decode.html) über einen lokalen Webserver.
2. Wähle **Beispiel laden**.
3. Wechsle unter **Ausgabe** zwischen **Klartext**, **CSV (deutsch)** und **CSV (international)**.

Die beiden Messungen stammen aus einer ASCII-Zeile und einem Binärsatz.
Dein Browser wertet beide lokal aus. Die [Playground-Anleitung](playground/readme.md)
erklärt die Ausgabe.

### Mit Deinem Logger starten

**[Voraussetzungen](docs/Installation.md#1-voraussetzungen)**

- Apache 2.4 mit `mod_rewrite`
- PHP mit `sodium`, `openssl`, `curl` und `mbstring`
- ein lokales Dateisystem mit Dateisperren

Der Server kommt ohne Datenbank, Composer und Node.js aus.

**Einrichtung**

1. **Server kopieren.** Kopiere nur [`utx_server/`](utx_server/) ins Webverzeichnis.
   Gib PHP Schreibrechte für `data/` und `user/data/`. Prüfe vor der Freigabe den
   [Zugriffsschutz](docs/Installation.md#6-prüfen) der internen Ordner.
2. **Webhook konfigurieren.** Kopiere [`sw/local.example.php`](utx_server/sw/local.example.php)
   nach `sw/local.php` und passe `user_hook_url` an den Installationspfad an.
3. **Admin-Passwort setzen.** Verwende mindestens zwölf Zeichen. Lege die
   Eingabedatei außerhalb des Webverzeichnisses ab und lösche sie danach.

   ```sh
   cd utx_server
   php sw/manage.php password \
     < "$HOME/password.txt"
   ```

4. **Gerät anlegen.** Öffne **Geräte & Logs** über HTTPS. Gib die Geräte-ID
   (16 Hexziffern) und den individuellen Zufallsschlüssel (32 Hexziffern) ein.
5. **Transport wählen.** Stelle am Gerät einen der folgenden Übertragungswege ein.

### UDP oder TCP?

Für den Weg vom Logger zum Server hast Du zwei Möglichkeiten. Mit **TCP**
oder **TCP (HTTP)** ist hier immer gemeint, dass der Logger die UTX-Pakete
per HTTP oder HTTPS über TCP sendet.

**UDP** ist meist die beste Wahl, wenn Dein Logger selten kleine Datenmengen
über eine langsame Funkverbindung wie **NB-IoT (LTE Narrowband)** sendet.
Für jede Meldung entfällt der TCP-Verbindungsaufbau. Das spart Funkzeit und
Energie. Dafür ist die Einrichtung auf dem Server aufwendiger, weil Du einen
eigenen UDP-Dienst einrichten und betreiben musst.

**TCP (HTTP)** kann bei **LTE-M, LTE Cat 1** und anderen schnellen Anbindungen
die bessere Wahl sein. Dort fällt der Verbindungsaufbau oft weniger ins Gewicht.
Wenn Du bereits Apache mit PHP nutzt, kann Dein Webserver die Meldungen direkt
entgegennehmen.

| Transport | Einrichtung |
| --- | --- |
| **UDP** | Starte den gemeinsamen Listener auf Port `1646` als [Linux-Dienst](deploy/linux/udpserver.service) oder unter Windows mit [`startudp.bat`](startudp.bat). |
| **TCP (HTTP)** | Sende einen HTTP- oder HTTPS-`POST` an `utx.php`. Apache führt das PHP-Skript ohne zusätzlichen Hintergrunddienst aus. |

Du kannst beide Varianten in derselben Installation nutzen. Der Logger kann
zwischen Transfers wechseln und seine UTX-Sitzung weiterverwenden.
Bei beiden hast Du die freie Wahl zwischen [ASCII und Binärdaten](#ascii-oder-binär).

> [!TIP]
> Nach dem ersten erfolgreichen Transfer findest Du die Sitzung unter
> **Geräte & Logs** und die Werte unter **Messdateien**.

[Installation unter Windows und Linux](docs/Installation.md) ·
[Ersten Transfer prüfen](docs/Installation.md#6-prüfen)

## Der User-Teil

Im **User-Teil** entscheidest Du, wie Deine Anwendung die Messwerte auswertet
und welche Aufträge der Logger erhält.

### Messdateien lesen

Öffne **Messdateien**, wähle Dein Gerät und eine Datei mit `RX` im Namen.
Im Kopf stehen Empfangszeit, Sitzung und Ereignis. So sieht die zweite Messung
aus dem Playground aus.

```text
!1704067200 0:20.5 1:-1.25 2:1000
```

| Eintrag | Bedeutung | Wert |
| --- | --- | --- |
| `!1704067200` | Messzeitpunkt | 1. Januar 2024, 00:00 UTC |
| `0:20.5` | Temperatur auf Kanal 0 | 20,5 °C |
| `1:-1.25` | Temperatur auf Kanal 1 | −1,25 °C |
| `2:1000` | Luftdruck auf Kanal 2 | 1000 hPa |

Die Einheiten stehen in der Zeile `!U Time …`. Ein Stern direkt nach dem `!`
kennzeichnet einen Alarm. Die zugehörige **TX-Datei** zeigt die Antwort des Servers.

### Messwerte, Logs und offene Aufträge finden

- **Messwerte und Antworten** findest Du unter **Messdateien**. Die RX- und
  TX-Dateien liegen in `user/data/<mac>/`.
- **Fehlende Werte** kannst Du unter **Geräte & Logs** im
  [Paketlog](docs/Betrieb.md#logs-lesen) in `data/var/…/dyn/` nachverfolgen.
  Sitzung und Ereignis verbinden beide Ansichten.
- **Offene Aufträge** siehst Du unter **Geräte & Logs** → **Auftrag an das Gerät**.
  Der Server speichert den Auftrag in `servercmd.json`.

### Eigene Logik einbauen

Der Kern prüft und entschlüsselt die Pakete und setzt UDP-Fragmente zusammen.
Erst dann schickt er den vollständigen Anwendungsblock per HTTP-POST an den
**Webhook**. Im JSON stehen Geräte-ID, Sitzung, Transport, Ereignis und die
Nutzdaten als `payload_b64`. Geräte- und Sitzungsschlüssel bleiben im Kern.

Im Verzeichnis [`user/sw/`](utx_server/user/sw/) arbeiten drei Dateien zusammen.

1. [`user_hook.php`](utx_server/user/sw/user_hook.php) prüft den Aufruf und
   decodiert Base64 zurück in die ursprünglichen Bytes.
2. [`PayloadText.php`](utx_server/user/sw/PayloadText.php) liest Status und
   Dateiblöcke. [`UtdDecode.php`](utx_server/user/sw/UtdDecode.php) übersetzt
   binäre Messsätze. Der Hook speichert die lesbare RX-Datei.
3. **`userCommand()`** erhält die Geräte-ID und den vollständigen Block als Bytes.
   Hier kannst Du Messungen speichern, Alarme bewerten oder ein Kommando zurückgeben.

```php
function userCommand(
    string $mac,
    string $payload
): ?string {
    // Hier Messungen verarbeiten.
    return null;
}
```

Mit `null` antwortet der Kern normalerweise mit der Uhrzeit. Ein zurückgegebener
Text wie `'sys bat'` wird zum Kommando. Gib ihn nur bei Bedarf
zurück, sonst führt ihn der Logger bei jedem Transfer erneut aus.

**Ein gespeicherter Geräteauftrag hat Vorrang.** Der Kern verwirft dann den Text
aus dem Hook. Die ausgehende Antwort geht nochmals zur Ablage an den Hook,
ohne `userCommand()` erneut aufzurufen.

> [!TIP]
> Der Logger wartet auf die Antwort. Der Webhook hat pro Aufruf höchstens
> **1,5 Sekunden**. Lege langsame Arbeiten in eine Warteschlange.
> Ein fehlgeschlagener RX-Aufruf kann zur erneuten Übertragung derselben
> Messwerte führen. Vermeide doppelte Einträge beim Speichern.

[PHP-Beispiel zum Auslesen der Messwerte](docs/Eigene_Auswertung.md#beispiel-messwerte-auslesen) ·
[Eigener Webhook mit HTTPS und Token](docs/Eigene_Auswertung.md#webhook-auf-einem-anderen-rechner)

## Aufträge an das Gerät

**Das Gerät beginnt jeden Austausch.** Pro Gerät gibt es eine Auftragsdatei
`servercmd.json`. Der Editor unter **Auftrag an das Gerät** schreibt diese Datei.
Ein schlafendes Gerät holt den Auftrag bei seinem nächsten Kontakt ab.

### Beispiel · Position per GNSS abfragen

```json
{
  "command": "app gnss",
  "remaining": 1,
  "ack": 0
}
```

- `remaining: 1` erlaubt einen Sendeversuch.
- `ack: 0` fordert nach der Ausführung eine sofortige, einmalige Statusmeldung an.

Speichere den Auftrag. In der nächsten TX-Datei siehst Du das Kommando.
Der Logger sucht seine Position und meldet das Ergebnis in einem späteren
RX-Block im Statusteil `4`. Dort stehen Breite, Länge und die Zeit bis zur
ersten Position oder eine Meldung zum fehlenden Empfang.

**Ein Sendeversuch belegt keine Zustellung.** Ob der Auftrag erfolgreich war,
erkennst Du an der [Rückmeldung des Geräts](docs/Betrieb.md#aufträge-an-ein-gerät).

### Weitere Geräteaufträge

- **Parameter ändern.** [Übertrage `iparam.utp`](docs/Betrieb.md#datei-an-ein-gerät)
  und prüfe die neuen Einstellungen am Gerät.
- **Firmware aktualisieren (FOTA).** Übertrage die Firmware blockweise.
  Erst nach Bestätigung der ganzen Datei gibt der Kern das im
  [selben Auftrag](docs/Betrieb.md#datei-an-ein-gerät) hinterlegte Updatekommando frei.
- **Fehlende Messungen holen.** Fordere mit
  [`app run data.utd 0 2400`](docs/Betrieb.md#datei-vom-gerät-holen)
  bis zu 2400 Byte ab Position 0 an. Die nächste Position ergibt sich aus
  Startposition und empfangener Länge.

### Vom Messwert zur Fernsteuerung

Ein kleines Pumpwerk zeigt, wie sich Grundideen von **SCADA** (überwachen,
Daten erfassen und fernsteuern) nutzen lassen. Der Logger meldet Pegel und
Alarmstatus. Die Anwendung prüft Zeitpunkt und Plausibilität, zeigt den Verlauf
und fordert bei Bedarf eine Freigabe an. Mit passender Gerätefirmware könnte
sie anschließend eine Ventilstellung vorgeben. Ein unabhängiger Rückmeldekontakt
würde beim nächsten Transfer die erreichte Stellung melden.

> [!WARNING]
> Schalter und Ventile sind ein Anwendungsbeispiel für eigene Firmware.
> UTX garantiert keine Reaktionszeit. Verriegelungen, Grenzwerte und das
> sichere Verhalten bei Funkausfall gehören vor Ort in die Steuerung.
>
> Für Stellbefehle müssen Anwendung und Gerät Berechtigung, Gültigkeitsdauer
> und Wiederholungen berücksichtigen. Eine Quittung ersetzt keine Rückmeldung
> der physischen Stellung. [Leitfaden zur OT-Sicherheit](https://csrc.nist.gov/pubs/sp/800/82/r3/final)

## Messdaten und Historienspeicher

Der Logger schreibt seine Messungen in `data.utd`. Der **JESFS-Ringspeicher**
bewahrt die jüngste Historie auch während eines Funklochs. Wenn der Speicher
voll ist, machen die ältesten Daten Platz für neue. Wie lange die Historie
zurückreicht, hängt von Speicherausbau, Messintervall und Satzgröße ab.
Je nach Modell stehen 512 KiB bis 16 MiB bereit. Mehrere Kanäle können
sich einen Zeitstempel teilen.

Beim nächsten automatischen Transfer sendet die Logger-Firmware bis zu **665 Byte**
aus `data.utd`. Bei größerem Rückstand sendet sie den neuesten Ausschnitt.
Ältere Bereiche kannst Du gezielt nachfordern, solange das Gerät sie noch
gespeichert hat. Der Messzeitpunkt bleibt auch bei späterer Übertragung erhalten.

### ASCII oder binär?

Unabhängig von UDP oder TCP wählst Du für jeden Messsatz eines von zwei Formaten.

**ASCII** eignet sich besonders zum Testen und für schnelle Auswertungen.
Zeitstempel, Kanalnummern, Messwerte und Alarme kannst Du direkt in der
Textzeile lesen. Für die automatische Auswertung genügt ein einfacher Parser.

**Binär** empfiehlt sich im Batteriebetrieb besonders auf schmalbandigen
Funkstrecken. Je länger das Modem sendet, desto mehr Energie braucht es.
Durch die kompakte Codierung passen mehr Messungen in ein Funkpaket und in
den Historienspeicher. Für dieselben Messwerte brauchst Du so oft weniger Sendezeit.

Die drei Werte aus dem [Beispiel](#messdateien-lesen) benötigen als ASCII-Zeile mit
Zeilenumbruch **34 Byte**. Derselbe [binäre Messsatz](docs/Binaere_Messdaten.md#10-referenzvektoren)
belegt **17 Byte** mit zwei float16-Werten, einem float32-Wert, Zeitstempel
und Steuerbytes. Damit halbiert sich die Größe des Messsatzes.

Im **Binärformat** wählst Du die Genauigkeit für jeden Messkanal einzeln.
**float32** (4 Byte pro Wert) bietet eine feine Auflösung und einen großen
Wertebereich. **float16** (2 Byte pro Wert) spart Platz, wenn gröbere Schritte
ausreichen. Bei float16 beträgt der Abstand zweier darstellbarer Werte bei
20 °C etwa 0,016 °C, bei 1000 mbar bereits 0,5 mbar.

Die Firmware kann ASCII- und Binärsätze in derselben Datei mischen.
Unter **Messdateien** zeigt der Server beide Formate als lesbaren Text an.

[Formate am Gerät einstellen](docs/Binaere_Messdaten.md#8-einstellungen-am-gerät)

## Referenzhardware und BLE

[![JPIoT-Referenzplatine mit NB-IoT über LTE und Bluetooth Low Energy](assets/jpiot.jpg)](https://jpiot.de/hwview/jpiot-pcb.html)

Die [JPIoT-Platine im 3D-Viewer](https://jpiot.de/hwview/jpiot-pcb.html)
hat zwei Zugänge.

- **LTE-NB (NB-IoT)** verbindet den Logger mit dem Server.
- **Bluetooth Low Energy (BLE)** verbindet vor Ort einen Browser oder eine App
  direkt mit dem Gerät. So kannst Du eine Messdatei lokal herunterladen und
  im [Playground](playground/readme.md) als CSV exportieren.

BLE nutzt denselben UTX-Schlüsselaustausch und dieselbe Paketverschlüsselung.
Die lokale Gegenstelle führt eine eigene Sitzung, unabhängig vom Server.

## Der Kern im Überblick

Der Kern bündelt die Aufgaben eines Brokers in einer PHP-Installation.
Er kennt die provisionierten Geräte, verwaltet Schlüssel und Zähler und hält
pro Gerät eine aktuelle Sitzung für UDP und TCP. Nach dem Austausch bleibt
für das Gerät weder eine Verbindung noch ein eigener Prozess reserviert.
Ein UDP-Listener bedient alle Geräte. Die Sitzung übersteht einen Neustart.

Wie viele Geräte eine Installation bedienen kann, hängt vor allem von der
Häufigkeit der Transfers, der Geschwindigkeit des Dateisystems und der
Laufzeit des Hooks ab.

Der Kern hält Paketlogs für die Diagnose vor. Beim Schreiben räumt er ältere
Logs im jeweiligen Verzeichnis auf (`log_days`, Vorgabe 7). Wie lange die
Messwerte erhalten bleiben, entscheidet der User-Teil. Das mitgelieferte
Beispiel löscht seine Textdateien nicht automatisch.

### Ein Paket in Zahlen

Das Beispiel enthält nur einen Dateiblock `F` für `data.utd`. Zum Messsatz
kommen 23 Byte für Typ, Länge, Dateinamen, Flags, Erstellungszeit und Position.
Aus **40 Byte Nutzdaten** werden **68 Byte UTX**.

![Aufbau eines UTX-Datenpakets mit 4 Byte Kopf, 8 Byte Geräte-ID, 40 Byte verschlüsselten Nutzdaten und 16 Byte GCM-Tag](assets/utx-paket.svg)

Der Kopf enthält Richtung, ID-Kennzeichen, Fragmentcode und Paketzähler.
Kopf und Geräte-ID sind sichtbar und durch den GCM-Tag mitgeschützt.

### Protokollaufwand je Transport

| Transport | Zusatz | Besonderheit |
| --- | ---: | --- |
| UDP | **28 Byte** | Bei 800 Byte Paketgröße bleiben 772 Byte Nutzdaten. Größere Blöcke verteilt UTX auf mehrere einzeln geschützte Datagramme. |
| TCP (HTTP) | **32 Byte** | 28 Byte UTX plus 4 Byte Längenfeld. TCP übernimmt die Aufteilung. |
| BLE | **20 Byte** | Die lokale Verbindung ordnet das Paket zu. Die Geräte-ID entfällt nach der ersten Anfrage. |

Die Angaben gelten für eine bestehende Sitzung. Zusätzliche Header etwa
für IP, UDP, TCP, HTTP und TLS sind hier nicht mitgezählt.
Der Schlüsselaustausch mit dem Server benötigt zwei UTX-Pakete zu je 44 Byte.

### Kennzeichen im Loggerblock

Ein Buchstabe kennzeichnet jeden Teil des entschlüsselten Loggerblocks.
Ein typischer Transfer kombiniert `S` und `F`. Der Kern antwortet zum Beispiel
mit `t` oder mit `z` und `r`.

| Richtung | Kennzeichen und Bedeutung |
| --- | --- |
| Gerät → Server | `S` Status, Position oder Bestätigung · `F` Dateibereich · `D` Verzeichnis |
| Server → Gerät | `t` Uhrzeit · `z` Kommando · `g` Dateiblock · `r` Quittung anfordern |

[Alle Nutzdatenformate](docs/Payload.md) · [Paketformat und Bitfelder](docs/UTX_crypto.md#2-paketformat)

## Sicherheit vom Gerät bis zum Kern

Der **Vertrauensanker (Root of Trust)** ist der geschützte Geräteschlüssel im
Mikrocontroller. Jedes Gerät teilt einen eigenen zufälligen 16-Byte-Schlüssel
(PSK) mit seiner Gegenstelle. Der PSK wird nie übertragen. Der Kern ist der
vertrauenswürdige Endpunkt auf dem Server. Erst nach erfolgreicher Prüfung
gibt er die Nutzdaten an die Anwendung weiter.

- **Sitzung aufbauen.** Beide Seiten erzeugen frische X25519-Schlüsselpaare.
  HKDF-SHA-256 leitet aus dem gemeinsamen Geheimnis und dem PSK den
  Sitzungsschlüssel ab. Erst ein gültiges Datenpaket bestätigt den Schlüsselbesitz.
- **Daten schützen.** AES-128-GCM verschlüsselt die Nutzdaten und erkennt
  Änderungen. Getrennte Zähler je Richtung verhindern, dass bereits akzeptierte
  Datenpakete erneut angenommen werden, auch beim Wechsel von UDP zu TCP.
- **Frühere Sitzungen schützen.** Nach dem Löschen der temporären privaten
  Schlüssel und des gemeinsamen Geheimnisses genügt ein später bekannt
  gewordener PSK allein nicht, um alte Mitschnitte zu entschlüsseln.
  Diese Eigenschaft heißt **Perfect Forward Secrecy (PFS)**.

> [!IMPORTANT]
> **Am Server endet die UTX-Verschlüsselung.** Schütze Klartextdateien,
> Paketlogs, Schlüssel und Backups. Betreibe die Verwaltung über HTTPS.
>
> Nach einer [Wiederherstellung](docs/Betrieb.md#sicherung-und-wiederherstellung)
> müssen die gespeicherten Sitzungen gelöscht werden, damit keine alten
> Zählerstände wiederverwendet werden.
>
> Für **FOTA** muss das Gerät zusätzlich die Herkunft der Firmware prüfen.
> Eine CRC32 allein kann das nicht leisten.

Die [Bewertung der Sicherheitsarchitektur](docs/Sicherheitsarchitektur.md)
bezieht sich auf Spezifikation, Serverprofil und eine statische Codeprüfung
(Stand `7bed6f9`). Hardware und konkrete Installation waren von der Prüfung ausgenommen.

## Warum UTX statt MQTT oder CoAP?

MQTT und CoAP legen fest, wie Geräte Nachrichten austauschen. Eine
Verschlüsselung gehört bei beiden nicht dazu. Ohne zusätzliche Schicht laufen
die Nutzdaten im Klartext über das Netz. Erst TLS oder DTLS sichert sie ab,
und genau diese Schicht verursacht auf kleinen Geräten den größten Aufwand.

**Bei UTX ist die Verschlüsselung fester Teil jedes Pakets.**

| | [MQTT](https://docs.oasis-open.org/mqtt/mqtt/v5.0/os/mqtt-v5.0-os.html) | [CoAP](https://www.rfc-editor.org/rfc/rfc7252.html#section-9) | **UTX** |
| --- | --- | --- | --- |
| **Prinzip** | Veröffentlichen und Abonnieren über einen Broker | Anfragen und Antworten ähnlich wie bei HTTP | Der Logger spiegelt neue Dateibereiche zum Server |
| **Transport** | TCP | UDP | UDP, TCP (HTTP) und BLE |
| **Nutzdaten im Protokoll** | Klartext | Klartext | verschlüsselt und gegen Manipulation geschützt |
| **Absicherung** | TLS als zusätzliche Schicht | DTLS als zusätzliche Schicht | im Paketformat festgelegt |
| **Neue Sitzung** | TCP-Aufbau und TLS-Handshake, etwa 1 kB bis 6 kB | DTLS-Handshake, bei DTLS 1.2 bis zu drei Durchgänge | ein Durchgang mit zwei Paketen zu je 44 Byte |
| **Gegenstelle** | Broker | CoAP-Server, oft mit DTLS-Proxy | ein PHP-Kern |

### MQTT – stark im Backbone, zu schwer für den Sensor

MQTT setzt eine TCP-Verbindung zum Broker voraus. Ein schlafender Sensor baut
für jede Meldung zuerst die TCP-Verbindung auf, handelt dann TLS aus und
meldet sich beim Broker an. Erst danach überträgt er seine Messwerte.

Allein der TLS-Handshake belegt in der Praxis etwa **1 kB** mit Session
Resumption und bis zu **6 kB** mit vollständiger Zertifikatskette. Bei wenigen
Byte Nutzdaten pro Kontakt entfällt damit fast die gesamte Funkzeit auf den
Verbindungsaufbau. Die Verbindung dauerhaft offen zu halten ist für ein
schlafendes Funkmodem keine Alternative.

**MQTT im Backbone.** Seine Stärke zeigt MQTT, sobald die Daten in der Cloud
sind. Wenn Du bereits einen MQTT-Broker nutzt, kann der User-Teil die geprüften
Messwerte an ihn weitergeben.

### CoAP – schlank, aber ohne eigene Verschlüsselung

CoAP steht für *Constrained Application Protocol* und wurde für Geräte mit
knappen Ressourcen entworfen. Kurze Anfragen und Antworten direkt über UDP
passen gut zu IoT-Sensoren. Zwei Aufgaben bleiben aber offen.

**Die Anwendungslogik.** Abläufe wie das Nachfordern historischer Daten oder
ein Firmware-Update musst Du selbst entwerfen und umsetzen.

**Die Verschlüsselung.** CoAP sieht dafür DTLS vor. Auf Mikrocontrollern ist
das mit erheblichem Aufwand verbunden.

- **DTLS 1.3 ist kaum verfügbar.** Der Standard
  ([RFC 9147](https://www.rfc-editor.org/rfc/rfc9147.html)) besteht seit
  April 2022. Mbed TLS, die TLS-Bibliothek von Zephyr und vielen anderen
  Embedded-Plattformen, unterstützt bisher nur DTLS 1.2. Auch unter Zephyr
  gelingt DTLS 1.3 nur mit der zusätzlich eingebundenen Bibliothek wolfSSL
  (Stand Dezember 2026).
- **DTLS 1.2 ist ein Auslaufmodell.** Es beruht auf TLS 1.2. NIST hat im
  November 2026 [angekündigt](https://csrc.nist.gov/News/2026/nist-will-revise-tls-guidelines),
  TLS 1.2 in der nächsten Fassung der SP 800-52 nur noch als Option zu führen.
- **Die Einrichtung ist verworren.** Protokollversion, Cipher-Suites,
  Zertifikate oder PSK-Identitäten müssen auf Gerät, Server und oft einem
  vorgeschalteten DTLS-Proxy zusammenpassen. Damit die Sitzung den
  Adresswechsel nach einer Schlafphase übersteht, kommen Connection IDs hinzu.
- Mit [OSCORE](https://www.rfc-editor.org/rfc/rfc8613.html) gibt es zwar für CoAP auch 
  eine Verschlüsselung auf Anwendungsebene. Sie ist ebenfalls eine Erweiterung
  mit eigenem Schlüsselaustausch, die Gerät und Server zusätzlich unterstützen
  müssen.

### UTX – Verschlüsselung im Paket statt als Zusatzschicht

UTX verwendet mit X25519, HKDF-SHA-256 und AES-128-GCM dieselben Bausteine wie
TLS 1.3 und DTLS 1.3. Es verzichtet aber auf alles, was deren Einrichtung
aufwändig macht.

- **Nichts auszuhandeln.** Verfahren und Version stehen fest. Es gibt keine
  Cipher-Suites, keine Zertifikate und keine Zertifikatsketten. Jedes Gerät
  hat genau einen individuellen Schlüssel.
- **88 Byte für eine neue Sitzung.** Der Schlüsselaustausch besteht aus zwei
  Paketen zu je 44 Byte und bietet Perfect Forward Secrecy.
- **Die Sitzung übersteht Schlaf und Transportwechsel.** Jedes Paket an den
  Server trägt die Geräte-ID. Der Kern findet die Sitzung damit unabhängig von
  IP-Adresse, Port und Transport. Nach einer Schlafphase sendet das Gerät
  sofort Daten, über UDP oder TCP, ohne neuen Schlüsselaustausch.
- **Geschützt vom Mikrocontroller bis zum Kern.** Modem, Mobilfunknetz und
  Internet transportieren nur verschlüsselte Nutzdaten. Das gilt auch für
  einfaches HTTP ohne TLS.
- **Ein PHP-Kern als Gegenstelle.** Er verarbeitet UDP und TCP (HTTP). Broker und
  DTLS-Proxy entfallen. Für HTTP(S) genügt ein einfacher Webserver ohne
  Root-Zugriff.
- **Quelloffen und nachvollziehbar.** [Spezifikation](docs/UTX_crypto.md),
  Server und [Testvektoren](docs/utx-vectors.json) liegen offen.

> [!NOTE]
> Der Preis dieser Einfachheit: UTX ist kein Standard eines Normungsgremiums,
> und das Verfahren lässt sich nicht aushandeln. Eigenschaften und Grenzen
> beschreibt die [Sicherheitsarchitektur](docs/Sicherheitsarchitektur.md).

### Von der Heimanwendung bis zum großen Sensornetz

Mit TCP (HTTP) eignet sich UTX schon für kleinste Anwendungen zu Hause. Mit UDP
auf einem eigenen Server wächst dieselbe Installation mit. Selbst 10.000
Sensoren, die alle zwei Minuten senden, erzeugen nur rund 83 Transfers pro
Sekunde. Auch in PHP auf üblichen Servern noch performant. Den Takt bestimmen dann vor allem das Dateisystem und die Laufzeit des Hooks.

**Ausblick.** Für sehr große Installationen sind folgende Ausbaustufen
vorgesehen. Für den normalen Betrieb sind sie nicht erforderlich.

- **Kern in Go.** Der PHP-Kern ist so aufgebaut, dass er sich leicht in eine
  kompilierte Sprache wie Go übertragen lässt. Ein dauerhaft laufender Dienst
  kann Pakete parallel verarbeiten und ist nocheinmal wesentlich performanter als PHP!
- **Geschützter Schlüsselspeicher.** Die Geräteschlüssel auf dem Server lassen
  sich in einen abgeschotteten Bereich auslagern, etwa ein HSM. Für kleine
  Server ist das meist zu aufwändig.
- **Überlastschutz im Kern.** Der PHP-Kern stimmt parallele Zugriffe über
  Dateisperren (`flock`) ab. Ein dauerhaft laufender Dienst kann Pakete anhand
  der Geräte-ID im Paketkopf früh sperren und zeitgesteuert wieder freigeben.
  So lassen sich Überlastangriffe (DoS) mit wenig Aufwand abfangen.
- **Werkzeuge.** Geplant sind eine regelmäßige Bereinigung der Paketlogs auch
  bei inaktiven Geräten, Beispiele für den Datenbankexport und weitere
  Werkzeuge im Playground.

## Dokumentation

| Was möchtest Du tun? | Hier geht es weiter |
| --- | --- |
| Den Server installieren oder aktualisieren | [Installation](docs/Installation.md) · [Linux-Vorlagen](deploy/linux/) |
| Geräte betreuen und Aufträge senden | [Betrieb](docs/Betrieb.md) · [Datenablage](docs/Datenablage.md) |
| Die Verarbeitung anpassen | [Eigene Auswertung](docs/Eigene_Auswertung.md) · [Payloads](docs/Payload.md) |
| Messdateien decodieren | [Binäre Messdaten](docs/Binaere_Messdaten.md) · [Dateidecoder](playground/readme.md) · [Testvektoren](docs/utd-vectors.json) |
| Eine Gegenstelle implementieren | [UTX-Protokoll](docs/UTX_crypto.md) · [Serverprofil](docs/Serverprofil.md) · [Testvektoren](docs/utx-vectors.json) |
| Den Betrieb absichern | [Sicherheitsarchitektur](docs/Sicherheitsarchitektur.md) |

## Epilog: Vom Reiten und Gehen

![Die Vorstellung formt unsere Ziele. Die Vernunft bestimmt den Weg.](assets/theway_de.jpg)

> _Wo wir reiten können, reiten wir - und wo wir gehen müssen, gehen wir._\
> _Und manchmal gehen wir, nicht weil wir müssen, sondern einfach nur, weil wir es noch können._\
> _Denn vom Sattel aus zeigt die Welt eine andere Schönheit als zu Fuß._\
> _Erst beides zusammen macht eine gute Reise aus._

Dieses Projekt ist mit menschlicher Urteilskraft und mit KI entstanden – ganz im
Sinne der [goldenen Mitte ('Mesotes') des Aristoteles](https://de.wikipedia.org/wiki/Mesotes): kein blindes Vertrauen, kein eitler Verzicht, sondern das rechte Werkzeug zur rechten Zeit.

_**Genießt das Reiten. Genießt das Gehen. Genießt die Reise!**_

## Lizenz

Server und Dokumentation stehen unter der [MIT-Lizenz](LICENSE).

