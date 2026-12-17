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
| [Betrieb](docs/Betrieb.md) | Seiten des Servers, Messdateien, Aufträge und Dateien an Geräte, Logs, Wartung |
| [Eigene Auswertung](docs/Eigene_Auswertung.md) | User-Webhook: Daten weiterverarbeiten, Kommandos zurückgeben |
| [Datenablage](docs/Datenablage.md) | Jede Datei, die der Server schreibt, mit ihren Feldern |
| [UTX-Protokoll](docs/UTX_crypto.md) | Paketformat, Schlüsselaustausch, AES-GCM, Zähler, Fragmentierung, Testvektoren |
| [Serverprofil](docs/Serverprofil.md) | Wie dieser Server UTX über HTTP und UDP umsetzt, Grenzen und Fristen |
| [Payloads des Loggers](docs/Payload.md) | Was ein Gerät sendet (`S`, `F`, `D`) und was der Server antwortet (`t`, `z`, `r`, `g`) |
| [Binäre Messdaten](docs/Binaere_Messdaten.md) | Format der Messwerte in `data.utd`, Fehlercodes, Referenzvektoren |

Maschinenlesbare Testdaten: [docs/utx-vectors.json](docs/utx-vectors.json)
(Verschlüsselung) und [docs/utd-vectors.json](docs/utd-vectors.json)
(Messdaten).

## Sicherheit in Kürze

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

## Lizenz

Server und Dokumentation stehen unter der MIT-Lizenz, Copyright (c) 2026
JoEmbedded.de. Nutzen, Ändern und Weitergeben sind frei, auch kommerziell.
Einzige Bedingung: Copyright-Vermerk und Lizenztext bleiben in Kopien
erhalten. Die Software wird ohne Gewährleistung bereitgestellt; die Urheber
haften nicht für Schäden aus ihrer Nutzung. Verbindlich ist der englische Text
in [LICENSE](LICENSE).
