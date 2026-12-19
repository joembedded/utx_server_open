# UTX-Server

**Messwerte empfangen, vor Ort auslesen und Geräte aus der Ferne steuern.**

Ein Logger wacht auf, sendet seine neuesten Messungen und nimmt auf dem Rückweg
einen Auftrag mit. Danach kann er wieder schlafen. Der UTX-Server übernimmt die
verschlüsselte Kommunikation. Im **User-Teil** entscheiden Sie, was aus den
Messwerten wird und wie das Gerät reagieren soll.

![Vom IoT-Logger über den UTX-Kern zum User-Webhook und mit der Antwort zurück](assets/utx-system.svg)

**Server 1.0.2** · **UTX 1.0.0** · PHP ab 8.1 · UDP und HTTP(S) · MIT-Lizenz

[Schnellstart](#schnellstart) · [Eigene Auswertung](#der-user-teil) · [Aufträge](#aufträge-an-das-gerät) · [SCADA](#vom-messwert-zur-fernsteuerung) · [Hardware & BLE](#referenzhardware-und-ble) · [Paketformat](#ein-paket-in-zahlen) · [Sicherheit](#sicherheit-vom-gerät-bis-zum-kern) · [Referenzen](#dokumentation)

## Schnellstart

**Ohne Hardware ausprobieren.** Öffnen Sie den [Dateidecoder](playground/utx_file_decode.html)
über einen lokalen Webserver und wählen Sie **Beispiel laden**. Die
[Anleitung](playground/readme.md) erklärt die Ausgabe. Wechseln Sie zwischen
Klartext und CSV. Die beiden Messungen stammen aus einer Textzeile und einem
Binärsatz. Der Browser wertet beide lokal aus.

**Mit eigenem Logger starten.** Sie brauchen Apache 2.4 mit `mod_rewrite`,
PHP mit `sodium`, `openssl`, `curl` und `mbstring` sowie ein lokales Dateisystem
mit Dateisperren. Der Server kommt ohne Datenbank, Composer und Node.js aus.

1. Kopieren Sie nur [`utx_server/`](utx_server/) ins Webverzeichnis.
   Geben Sie PHP Schreibrechte für `data/` und `user/data/`. Prüfen Sie vor der
   Freigabe den [Zugriffsschutz](docs/Installation.md#6-prüfen) der internen Ordner.
2. Kopieren Sie [`sw/local.example.php`](utx_server/sw/local.example.php) nach
   `sw/local.php` und passen Sie `user_hook_url` an den Installationspfad an.
3. Setzen Sie das Admin-Passwort mit mindestens zwölf Zeichen. Die Eingabedatei
   liegt außerhalb des Webverzeichnisses. Entfernen Sie sie anschließend.

   ```sh
   cd utx_server
   php sw/manage.php password \
     < "$HOME/password.txt"
   ```

4. Öffnen Sie **Geräte & Logs** über HTTPS. Legen Sie das Gerät mit seiner
   ID (16 Hexziffern) und seinem individuellen Zufallsschlüssel (32 Hexziffern) an.
5. Wählen Sie am Gerät den Transport. Nach dem ersten erfolgreichen Transfer
   sehen Sie die Sitzung unter **Geräte & Logs** und die Werte unter **Messdateien**.

| Transport | So erreichen die Geräte den Kern |
|---|---|
| **HTTP(S)** | Ein `POST` an `utx.php` genügt. Apache und PHP übernehmen den Empfang, auch ohne eigenen Hintergrunddienst. |
| **UDP** | Starten Sie den gemeinsamen Listener auf Port `1646` als [Linux-Dienst](deploy/linux/udpserver.service) oder unter Windows mit [`startudp.bat`](startudp.bat). |
| **Beides** | Führen Sie beide Wege auf dieselbe Installation. Das Gerät kann zwischen Transfers wechseln und seine Sitzung weiterverwenden. |

Bei kleinen, seltenen Sendungen kann der Aufbau einer neuen TCP- und eventuell
TLS-Verbindung mehr Funkzeit und Energie kosten als ein UDP-Austausch. Wie viel,
hängt von Modem, Netz und Verbindungsdauer ab.

[Installation unter Windows und Linux](docs/Installation.md) · [Ersten Transfer prüfen](docs/Installation.md#6-prüfen)

## Der User-Teil

**Ein Blick in die Messdateien genügt für den Einstieg.** Wählen Sie ein Gerät
und öffnen Sie eine Datei mit `RX` im Namen. Im Kopf stehen Empfangszeit,
Sitzung und Ereignis. Die zweite Messung aus dem Playground erscheint dort in dieser Form.

```text
!1704067200 0:20.5 1:-1.25 2:1000
```

`1704067200` ist der Messzeitpunkt, der 1. Januar 2024 um 00:00 UTC.
Im Playground messen Kanal 0 und 1 **20,5 °C** und **−1,25 °C**.
Kanal 2 meldet einen Luftdruck von **1000 hPa**.
Die Einheiten stehen in der Zeile `!U Time …`. Ein Stern direkt nach dem `!`
kennzeichnet einen Alarm. Die zugehörige **TX-Datei** zeigt die Antwort des Servers.

| Ihre Frage | Wo Sie nachsehen |
|---|---|
| Welche Werte hat das Gerät gemessen? | **Messdateien** → RX und TX in `user/data/<mac>/` |
| Warum fehlen Werte? | **Geräte & Logs** → [Paketlog](docs/Betrieb.md#logs-lesen) in `data/var/…/dyn/`. Sitzung und Ereignis verbinden beide Ansichten. |
| Welcher Auftrag wartet auf das Gerät? | **Geräte & Logs** → **Auftrag an das Gerät** → `servercmd.json` |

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
   Hier können Sie Messungen speichern, Alarme bewerten oder ein Kommando zurückgeben.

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
Text wie `'sys bat'` wird zum Kommando. Geben Sie ihn nur bei Bedarf
zurück, sonst führt ihn der Logger bei jedem Transfer erneut aus.
Ein gespeicherter Geräteauftrag hat Vorrang. Der Kern verwirft dann den Text aus dem Hook. Die ausgehende Antwort
geht nochmals zur Ablage an den Hook, ohne `userCommand()` erneut aufzurufen.

> [!TIP]
> Der Logger wartet auf die Antwort. Der Webhook hat pro Aufruf höchstens
> **1,5 Sekunden**. Legen Sie langsame Arbeiten in eine Warteschlange.
> Ein fehlgeschlagener RX-Aufruf kann zur erneuten Übertragung derselben
> Messwerte führen. Vermeiden Sie doppelte Einträge beim Speichern.

[PHP-Beispiel zum Auslesen der Messwerte](docs/Eigene_Auswertung.md#beispiel-messwerte-auslesen) · [Eigener Webhook mit HTTPS und Token](docs/Eigene_Auswertung.md#webhook-auf-einem-anderen-rechner)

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

Speichern Sie den Auftrag. In der nächsten TX-Datei sehen Sie das Kommando.
Der Logger sucht seine Position und meldet das Ergebnis in einem späteren
RX-Block im Status-Teil `4`. Dort stehen Breite, Länge und die Zeit bis zur
ersten Position oder eine Meldung zum fehlenden Empfang.

`remaining: 1` erlaubt einen Sendeversuch. `ack: 0` fordert eine sofortige
Statusmeldung nach der Ausführung an, ohne Wiederholung dieser Meldung.
**Ein Sendeversuch belegt keine Zustellung.** Den Erfolg sehen Sie erst an der
[Rückmeldung des Geräts](docs/Betrieb.md#aufträge-an-ein-gerät).

| Aufgabe | Vorgehen |
|---|---|
| Parameter ändern | [`iparam.utp` übertragen](docs/Betrieb.md#datei-an-ein-gerät) und die neuen Einstellungen am Gerät prüfen. |
| Firmware aktualisieren (FOTA) | Die Firmware blockweise übertragen. Erst nach Bestätigung der ganzen Datei gibt der Kern das im selben Auftrag hinterlegte Updatekommando frei. [Vollständiger Auftrag](docs/Betrieb.md#datei-an-ein-gerät) |
| Fehlende Messungen holen | Mit [`app run data.utd 0 2400`](docs/Betrieb.md#datei-vom-gerät-holen) bis zu 2400 Byte ab Position 0 anfordern. Die nächste Position ergibt sich aus Startposition und empfangener Länge. |

### Vom Messwert zur Fernsteuerung

Ein kleines Pumpwerk zeigt, wie sich Grundideen von **SCADA** (Überwachen,
Daten erfassen und fernsteuern) nutzen lassen. Der Logger meldet Pegel und
Alarmstatus. Die Anwendung prüft Zeitpunkt und Plausibilität, zeigt den Verlauf
und fordert bei Bedarf eine Freigabe an. Mit passender Gerätefirmware könnte
sie anschließend eine Ventilstellung vorgeben. Ein unabhängiger Rückmeldekontakt
würde beim nächsten Transfer die erreichte Stellung melden.

> [!WARNING]
> Schalter und Ventile sind ein Anwendungsbeispiel für eigene Firmware.
> UTX garantiert keine Reaktionszeit. Verriegelungen, Grenzwerte und das
> sichere Verhalten bei Funkausfall gehören vor Ort in die Steuerung.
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
Ältere Bereiche können Sie gezielt nachfordern, solange das Gerät sie noch
vorhält. Der Messzeitpunkt bleibt auch bei späterer Übertragung erhalten.

### ASCII beim Testen, Binärdaten im Feld

| Format | Platz pro Wert | Entscheidungshilfe |
|---|---:|---|
| **ASCII** | variabel | Beim Einrichten direkt lesbar. Kanalnummern, Zeit und Alarme lassen sich ohne Decoder prüfen. |
| **float32** | 4 Byte | Für Messungen mit feiner Auflösung oder großem Wertebereich. |
| **float16** | 2 Byte | Für Kanäle, für die gröbere Schritte ausreichen. Bei 20 °C beträgt der Abstand zweier darstellbarer Werte etwa 0,016 °C, bei 1000 mbar bereits 0,5 mbar. |

Die drei Werte aus dem [Beispiel](#der-user-teil) benötigen als ASCII-Zeile mit
Zeilenumbruch **34 Byte**. Derselbe [binäre Messsatz](docs/Binaere_Messdaten.md#10-referenzvektoren)
belegt **17 Byte** mit zwei float16-Werten, einem float32-Wert, Zeitstempel
und Steuerbytes. So passen mehr Messungen in den Speicher und in ein Funkpaket.

Die Firmware kann die Breite je Messkanal wählen und Text- und Binärsätze in
derselben Datei mischen. Die Anzeige unter **Messdateien** bleibt lesbar.
[Formate am Gerät einstellen](docs/Binaere_Messdaten.md#8-einstellungen-am-gerät)

## Referenzhardware und BLE

[![JPIoT-Referenzplatine mit NB-IoT über LTE und Bluetooth Low Energy](assets/jpiot.jpg)](https://jpiot.de/hwview/jpiot-pcb.html)

Die [JPIoT-Platine im 3D-Viewer](https://jpiot.de/hwview/jpiot-pcb.html)
hat zwei Zugänge. Über **LTE-NB (NB-IoT)** erreicht der Logger den Server.
Vor Ort verbindet sich ein Browser oder eine App über **Bluetooth Low Energy**
direkt mit dem Gerät. So können Sie zum Beispiel eine Messdatei lokal
herunterladen und im [Playground](playground/readme.md) als CSV exportieren.

BLE nutzt denselben UTX-Schlüsselaustausch und dieselbe Paketverschlüsselung.
Die lokale Gegenstelle führt eine eigene Sitzung, unabhängig vom Server.

## Der Kern im Überblick

Der Kern bündelt die Aufgaben eines Brokers in einer PHP-Installation.
Er kennt die provisionierten Geräte, verwaltet Schlüssel und Zähler und hält
pro Gerät eine aktuelle Sitzung für UDP und HTTP(S). Nach dem Austausch bleibt
keine Verbindung und kein eigener Prozess für das Gerät reserviert. Ein
UDP-Listener bedient alle Geräte. Die Sitzung übersteht einen Neustart.
Wie viele Geräte eine Installation bedienen kann, hängt vor allem von der
Häufigkeit der Transfers, der Geschwindigkeit des Dateisystems und der Laufzeit des Hooks ab.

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

| Transport | Zusatz pro Datenpaket | Besonderheit |
|---|---:|---|
| UDP | **28 Byte** | Bei 800 Byte Paketgröße bleiben 772 Byte Nutzdaten. Größere Blöcke verteilt UTX auf mehrere einzeln geschützte Datagramme. |
| HTTP(S) | **32 Byte** | 28 Byte UTX plus 4 Byte Längenfeld. TCP übernimmt die Aufteilung. |
| BLE | **20 Byte** | Die lokale Verbindung ordnet das Paket zu. Die Geräte-ID entfällt nach der ersten Anfrage. |

Die Angaben gelten für eine bestehende Sitzung. Zusätzliche Header etwa
für IP, UDP, HTTP und TLS sind hier nicht mitgezählt. Der Schlüsselaustausch mit dem Server benötigt
zwei UTX-Pakete zu je 44 Byte.

**Ein Buchstabe kennzeichnet jeden Teil** des entschlüsselten Loggerblocks.
Ein typischer Transfer kombiniert `S` und `F`. Der Kern antwortet zum Beispiel
mit `t` oder mit `z` und `r`.

| Richtung | Kennzeichen und Bedeutung |
|---|---|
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
  Datenpakete erneut angenommen werden, auch beim Wechsel von UDP zu HTTP.
- **Frühere Sitzungen schützen.** Nach dem Löschen der temporären privaten
  Schlüssel und des gemeinsamen Geheimnisses genügt ein später bekannt
  gewordener PSK allein nicht, um alte Mitschnitte zu entschlüsseln.
  Diese Eigenschaft heißt **Perfect Forward Secrecy (PFS)**.

> [!IMPORTANT]
> Am Server endet die UTX-Verschlüsselung. Schützen Sie Klartextdateien,
> Paketlogs, Schlüssel und Backups. Betreiben Sie die Verwaltung über HTTPS.
> Nach einer [Wiederherstellung](docs/Betrieb.md#sicherung-und-wiederherstellung)
> müssen die gespeicherten Sitzungen gelöscht werden, damit keine alten
> Zählerstände wiederverwendet werden. Für FOTA muss das Gerät zusätzlich
> die Herkunft der Firmware prüfen. Eine CRC32 allein kann das nicht leisten.

Die [Bewertung der Sicherheitsarchitektur](docs/Sicherheitsarchitektur.md)
bezieht sich auf Spezifikation, Serverprofil und eine statische Codeprüfung
(Stand `7bed6f9`). Hardware und konkrete Installation waren von der Prüfung ausgenommen.

### Warum UTX statt MQTT oder CoAP?

| Ansatz | Wofür er sich eignet |
|---|---|
| [MQTT](https://docs.oasis-open.org/mqtt/mqtt/v5.0/os/mqtt-v5.0-os.html) | Viele Teilnehmer veröffentlichen und abonnieren Nachrichten über einen Broker. MQTT nutzt meist TCP und lässt sich mit TLS absichern. |
| [CoAP](https://www.rfc-editor.org/rfc/rfc7252.html#section-9) | Geräte stellen Ressourcen bereit. CoAP funktioniert direkt über UDP mit DTLS, auch ohne Proxy. Außerdem gibt es [TCP und TLS](https://www.rfc-editor.org/rfc/rfc8323.html) sowie [OSCORE](https://www.rfc-editor.org/rfc/rfc8613.html) zum Schutz auf Anwendungsebene. |
| **UTX** | Der Logger meldet sich kurz und holt dabei seinen Auftrag ab. Die Verschlüsselung steckt im UTX-Paket. Ein einziger PHP-Kern verarbeitet beide Servertransporte ohne zusätzlichen Broker oder DTLS-Proxy. |

Für eine bestehende Infrastruktur mit vielen Abonnenten kann der User-Teil
die geprüften Werte auch an einen MQTT-Broker weitergeben.

## Dokumentation

| Wenn Sie … | Lesen Sie … |
|---|---|
| installieren oder aktualisieren | [Installation](docs/Installation.md) · [Linux-Vorlagen](deploy/linux/) |
| Geräte betreuen und Aufträge senden | [Betrieb](docs/Betrieb.md) · [Datenablage](docs/Datenablage.md) |
| die Verarbeitung anpassen | [Eigene Auswertung](docs/Eigene_Auswertung.md) · [Payloads](docs/Payload.md) |
| Messdateien decodieren | [Binäre Messdaten](docs/Binaere_Messdaten.md) · [Dateidecoder](playground/readme.md) · [Testvektoren](docs/utd-vectors.json) |
| eine Gegenstelle implementieren | [UTX-Protokoll](docs/UTX_crypto.md) · [Serverprofil](docs/Serverprofil.md) · [Testvektoren](docs/utx-vectors.json) |
| den Betrieb absichern | [Sicherheitsarchitektur](docs/Sicherheitsarchitektur.md) |

**Ausblick.** Für größere Sensornetze sind eine regelmäßige Bereinigung der
Paketlogs auch bei inaktiven Geräten, Beispiele für den Datenbankexport und
weitere Werkzeuge im Playground geplant.

## Lizenz

Server und Dokumentation stehen unter der [MIT-Lizenz](LICENSE).
Die Abbildung der JPIoT-Platine basiert auf dem 3D-Modell von Jo (© 2025, MIT).
