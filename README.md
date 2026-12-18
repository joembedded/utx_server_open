# UTX-Server

**Version 1.0.2 · Protokoll UTX V1.0.0**

Der UTX-Server nimmt die Daten von IoT-Loggern entgegen, legt sie lesbar ab
und gibt den Geräten Aufträge mit auf den Rückweg. Die Geräte senden
verschlüsselt über **UDP** oder **HTTP(S)**; der Server ist reines PHP und
läuft unter einem gewöhnlichen Apache. Es gibt keine Datenbank, kein Composer
und keine weiteren Abhängigkeiten.

Protokoll, Verschlüsselung und alle Datenformate sind vollständig offengelegt
(siehe [Dokumentation](#dokumentation)). Wer möchte, kann damit auch eine
eigene Gegenstelle bauen.

> [!IMPORTANT]
> **🚀 TL;DR · Vom ersten Sensor zum großen IoT-Netz**
>
> - **Leicht zu verstehen.** Der Serverkern umfasst rund 76 KiB PHP-Code.
>   Für den Start reichen PHP und Apache, ganz ohne Datenbank oder Composer.
> - **Einfach zu erweitern.** UTX übernimmt die **verschlüsselte Kommunikation**.
>   Die eigene Anwendung lässt sich über den [Webhook](docs/Eigene_Auswertung.md)
>   anbinden und unabhängig vom Serverkern weiterentwickeln.
> - **Portierbar.** Für Netze mit hohem Datenaufkommen und einer grossen ANzahl Sensoren lässt sich der Kern
>   als Microservice in Go umsetzen. Der PHP-Code, das [offene Protokoll](docs/UTX_crypto.md)
>   und die [Testvektoren](docs/utx-vectors.json) liefern dafür die Referenz.

> [!NOTE]
> **Blackbox für Messdaten**
>
> Wie ein Flugschreiber zeichnen die UTX-Logger auch bei Funkausfällen
> weiter auf. Die Messwerte bleiben im JESFS-Ringspeicher erhalten.
>
> - **Kurze Ausfälle** überbrückt der Logger automatisch. Er sendet die
>   fehlenden Messwerte bei der nächsten erfolgreichen Übertragung mit.
> - **Nach längeren Ausfällen** kann der Server
>   [fehlende Abschnitte gezielt nachfordern](docs/Betrieb.md#datei-vom-gerät-holen),
>   solange sie im Ringspeicher noch nicht überschrieben wurden.
>
> Je nach Modell stehen **512 KiB bis 16 MiB** bereit. Bei 2 Byte pro
> F16-Messwert fassen 512 KiB rechnerisch rund **260.000 Einzelwerte**
> ohne Verwaltungsdaten. Je mehr Kanäle sich einen Zeitstempel teilen,
> desto mehr Platz bleibt für Messwerte.
>
> Das [binäre UTX-Format](docs/Binaere_Messdaten.md) spart Funkzeit und
> kann die Datenmenge gegenüber ASCII je nach Messwerten und Kanalformat
> um den **Faktor 4 bis 6** reduzieren. Escape-Sequenzen halten `0xFF` als
> Dateiende für JESFS frei. Auf ASCII lässt sich jederzeit zurückschalten.

## Was der Server tut

| Aufgabe | Wo |
|---|---|
| Geräte mit ihrem Schlüssel anlegen | **Geräte & Logs** oder Kommandozeile |
| Verschlüsselte Daten annehmen (UDP und HTTP, auch im Wechsel) | `utx.php`, UDP-Listener |
| Messdaten und Status im Klartext ablegen und anzeigen | **Messdateien**, `user/data/<mac>/` |
| Kommandos und Dateien an ein Gerät senden (Parameter, Firmware) | **Auftrag an Gerät** |
| Jedes Paket protokollieren | **Geräte & Logs**, `data/var/…/dyn/` |
| Eigene Auswertung anschließen | `user/sw/user_hook.php` |

Das Gerät beginnt jeden Austausch. Der Server antwortet nur; er öffnet nie
selbst eine Verbindung zu einem Gerät.

## Inhalt des Pakets

```text
utx_server/          der Server: diesen Ordner in das Webverzeichnis kopieren
  index.php            Startseite
  utx.php              Endpunkt für Geräte über HTTP(S)
  admin/               Geräte, Logs, Messdateien, Aufträge (mit Anmeldung)
  sw/                  Protokoll, Speicher, UDP-Listener, Konfiguration
  user/sw/             Auswertung der Daten (User-Webhook), hier eigene Logik
  user/data/           Messdateien je Gerät (entsteht im Betrieb)
  data/                Geräte, Schlüssel, Sessions, Logs (entsteht im Betrieb)
deploy/linux/        Vorlagen für Linux: Apache, systemd, Installationsskript
docs/                Dokumentation
playground/          Hilfsprogramme und Testdaten, vom Server unabhängig
startudp.bat         UDP-Listener unter Windows starten
LICENSE              Komplett unter MIT Lizenz
```

## Schnellstart

Ausführlich mit allen Einstellungen: [docs/Installation.md](docs/Installation.md).

1. **Voraussetzungen:** PHP ab 8.1 mit `sodium`, `openssl`, `curl`,
   `mbstring`; Apache 2.4 mit `mod_rewrite`.
2. **Kopieren:** den Ordner `utx_server/` in das Webverzeichnis legen, z. B.
   als `http://localhost/utx_server/`.
3. **Einstellen:** `sw/local.example.php` nach `sw/local.php` kopieren und
   `user_hook_url` an die eigene Adresse anpassen.
4. **Admin-Passwort setzen** (mindestens 12 Zeichen, aus einer Datei):

   ```sh
   cd utx_server
   php sw/manage.php password < password.txt
   ```

5. **Gerät anlegen:** auf der Seite **Geräte & Logs** die MAC (16
   Hexziffern) und den PSK (32 Hexziffern) des Geräts eintragen.
6. **UDP-Listener starten:** auf **Geräte & Logs** mit **Starten**, unter
   Windows auch mit `startudp.bat`, unter Linux als Dienst.
7. **Gerät senden lassen.** Seine Daten erscheinen unter **Messdateien**.

## Dokumentation

| Dokument | Inhalt |
|---|---|
| [Installation](docs/Installation.md) | Windows/XAMPP, Linux, Konfiguration, Geräte anlegen, Aktualisieren |
| [Sicherheitsarchitektur](docs/Sicherheitsarchitektur.md) | Externe Bewertung der Vertrauensgrenzen, Schutzmechanismen und Aufgaben des Serverbetriebs |
| [Betrieb](docs/Betrieb.md) | Seiten des Servers, Messdateien, Aufträge und Dateien an Geräte, Logs, Wartung |
| [Eigene Auswertung](docs/Eigene_Auswertung.md) | User-Webhook: Daten weiterverarbeiten, Kommandos zurückgeben |
| [Datenablage](docs/Datenablage.md) | Jede Datei, die der Server schreibt, mit ihren Feldern |
| [UTX-Protokoll](docs/UTX_crypto.md) | Paketformat, Schlüsselaustausch, AES-GCM, Zähler, Fragmentierung, Testvektoren |
| [Serverprofil](docs/Serverprofil.md) | Wie dieser Server UTX über HTTP und UDP umsetzt, Grenzen und Fristen |
| [Payloads des Loggers](docs/Payload.md) | Was ein Gerät sendet (`S`, `F`, `D`) und was der Server antwortet (`t`, `z`, `r`, `g`) |
| [Binäre Messdaten](docs/Binaere_Messdaten.md) | Format der Messwerte in `data.utd`, Fehlercodes, Referenzvektoren |
| [UTX-Dateidecoder im Playground](playground/readme.md) | Eine per BLE geladene UTD-Datei im Browser lesen und als TXT oder CSV speichern |

Maschinenlesbare Testdaten: [docs/utx-vectors.json](docs/utx-vectors.json)
(Verschlüsselung) und [docs/utd-vectors.json](docs/utd-vectors.json)
(Messdaten).

## Sicherheit in Kürze

> [!IMPORTANT]
> **Wo endet der Schutz durch UTX?** Die [externe Prüfung der Sicherheitsarchitektur](docs/Sicherheitsarchitektur.md)
> beschreibt, wie UTX Messdaten und Steuerbefehle zwischen Mikrocontroller
> und Server schützt. Auf dem Server liegen die entschlüsselten Daten im
> Klartext vor. Vor der Inbetriebnahme sollten Betreiber daher die
> [Schutzmaßnahmen für den Serverbetrieb](docs/Sicherheitsarchitektur.md#aufgaben-des-serverbetriebs)
> prüfen.
>
> Die Bewertung umfasst die Protokollspezifikation, das Serverprofil und
> eine statische Prüfung des Servercodes (Stand `7bed6f9`). Die Gerätehardware
> und die konkrete Serverinstallation waren nicht Gegenstand der Prüfung.

- Jedes Gerät hat einen **eigenen, zufälligen PSK** (16 Byte). Er steht auf
  dem Server in `data/` und wird nie übertragen.
- `data/`, `sw/` und `user/data/` dürfen über HTTP nicht erreichbar sein. Die
  mitgelieferten `.htaccess`-Dateien sorgen dafür, wenn Apache sie auswertet
  (`AllowOverride All`); sonst die Konfiguration aus `deploy/linux/` nehmen.
- Die Verwaltungsseiten nur über **HTTPS** öffentlich erreichbar machen: Die
  Daten der Geräte sind verschlüsselt, das Admin-Passwort im Browser sonst
  nicht.
- Sicherungen von `data/` enthalten Schlüssel. Nach dem Zurückspielen einer
  Sicherung die Sessions löschen ([Betrieb](docs/Betrieb.md#sicherung-und-wiederherstellung)).

## Nächste Schritte

Ziel ist ein UTX-Server, der im Dauerbetrieb mehrere Tausend Sensoren
zuverlässig betreuen kann. Der Serverkern übernimmt die Kommunikation mit
den Geräten und hält die Paketprotokolle für eine begrenzte Zeit vor.
Wie die Messdaten ausgewertet und dauerhaft gespeichert werden, entscheidet
die jeweilige Anwendung.

Heute protokolliert der Server die Pakete pro Gerät und Tag in JSONL-Dateien.
Jeden vollständigen, geprüften Anwendungsblock übergibt er an den
[User-Webhook](docs/Eigene_Auswertung.md) (`user/sw/user_hook.php`), unabhängig
davon, ob er über UDP oder HTTP(S) eingetroffen ist. Das mitgelieferte
Beispiel legt die Daten als lesbare Textdateien ab.

### Geplante Erweiterungen

- **Speicherbedarf begrenzen.** Beim Schreiben neuer Einträge entfernt der
  Server bereits ältere Paketlogs. Eine regelmäßige Bereinigung soll die
  eingestellten Aufbewahrungsfristen auch für Geräte durchsetzen, die sich
  nicht mehr melden. Die Messdateien der Anwendung in `user/data/` bleiben
  davon getrennt. Für sie legt der Betreiber fest, was er archivieren oder
  löschen möchte.
- **Datenbankexport ermöglichen.** Der User-Webhook soll Messwerte und
  Statusdaten in einem frei wählbaren Format an die gewünschte Datenbank
  übergeben können. Dokumentierte Beispiele sollen zeigen, wie sich etwa
  Geräte-ID, Zeitstempel, Kanal, Messwert und Alarmstatus den Feldern einer
  eigenen Datenbank zuordnen lassen. Der Serverkern bleibt dabei unabhängig
  von der gewählten Datenbank.
- **[Playground](playground/readme.md) erweitern.** Hier sammeln wir
  Testdaten und Werkzeuge, mit denen sich unterschiedliche Datenformate
  und Inhalte unabhängig vom laufenden Server untersuchen lassen. Den Anfang
  macht der [UTX-Dateidecoder](playground/utx_file_decode.html). Er liest
  komprimierte Binärsätze und unkomprimierte Textzeilen auch innerhalb
  derselben Datei, zeigt den Inhalt im Browser an und exportiert Messwerte
  als CSV.

## Lizenz

Server und Dokumentation stehen unter der MIT-Lizenz, Copyright (c) 2026. Nutzen, Ändern und Weitergeben sind frei, auch kommerziell.
Einzige Bedingung: Copyright-Vermerk und Lizenztext bleiben in Kopien
erhalten. Die Software wird ohne Gewährleistung bereitgestellt; die Urheber
haften nicht für Schäden aus ihrer Nutzung. Verbindlich ist der englische Text
in [LICENSE](LICENSE).
