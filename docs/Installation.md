# Installation

Diese Anleitung führt von der leeren Maschine bis zum ersten Gerät, das Daten
abliefert. Den laufenden Betrieb beschreibt [Betrieb.md](Betrieb.md).

- [1. Voraussetzungen](#1-voraussetzungen)
- [2. Windows mit XAMPP](#2-windows-mit-xampp)
- [3. Linux mit Apache](#3-linux-mit-apache)
- [4. Konfiguration](#4-konfiguration)
- [5. Geräte anlegen](#5-geräte-anlegen)
- [6. Prüfen](#6-prüfen)
- [7. Aktualisieren](#7-aktualisieren)

## 1. Voraussetzungen

| Was | Anforderung |
|---|---|
| PHP | ab 8.1, mit den Erweiterungen `sodium`, `openssl`, `curl`, `mbstring` |
| Webserver | Apache 2.4 mit `mod_rewrite`; `AllowOverride All` für den Ordner oder die Konfiguration aus `deploy/linux/` |
| PHP auf der Kommandozeile | für den UDP-Listener und die Wartungsbefehle |
| Netz | Geräte erreichen den Server über UDP (Vorgabe Port **1646**) und/oder über HTTP(S) |
| Dateisystem | lokal, mit verlässlichen Dateisperren; kein Netzlaufwerk (NFS) |
| Schreibrechte | für PHP in `data/` und `user/data/` |
| PHP-Einstellung | `display_errors` aus (so steht es in der `php.ini` für den Produktivbetrieb). Geräte bekommen binäre Antworten; eine eingeblendete PHP-Meldung würde sie unbrauchbar machen. Meldungen gehören ins Log (`log_errors`) |

Eine Datenbank, Composer oder Node.js werden nicht gebraucht.

Der PHP-Entwicklungsserver (`php -S`) wertet `.htaccess` nicht aus und ist für
einen öffentlichen Betrieb ungeeignet.

## 2. Windows mit XAMPP

1. Den Ordner `utx_server/` aus dem Paket nach `C:\xampp\htdocs\` kopieren.
   Die Startseite ist dann `http://localhost/utx_server/`.
2. `utx_server\sw\local.example.php` nach `utx_server\sw\local.php` kopieren.
   Liegt der Ordner unter einem anderen Namen oder Pfad, darin `user_hook_url`
   anpassen ([4. Konfiguration](#4-konfiguration)).
3. Das Admin-Passwort setzen. Es muss mindestens 12 Zeichen haben und wird aus
   einer Datei gelesen, damit es nicht in der Befehlshistorie steht. In der
   Eingabeaufforderung (`cmd`):

   ```bat
   cd /d C:\xampp\htdocs\utx_server
   C:\xampp\php\php.exe sw\manage.php password < password.txt
   ```

   Die Datei enthält nur das Passwort in einer Zeile; am sichersten aus
   Buchstaben, Ziffern und einfachen Sonderzeichen (ASCII), damit es im
   Browser genauso ankommt. Gespeichert wird nur ein Hash, in
   `sw\local.php`. Die Datei `password.txt` danach löschen.
4. Apache im XAMPP Control Panel starten und `http://localhost/utx_server/`
   öffnen. **Geräte & Logs** fragt nach dem Admin-Passwort.
5. Den UDP-Listener starten: auf **Geräte & Logs** mit **Starten**, oder mit
   `startudp.bat` aus dem Paket (liegt PHP nicht unter `C:\xampp\php`, den
   Pfad darin anpassen), oder mit `utx_server\start-server.ps1`. Der Status
   auf der Seite muss **LÄUFT** zeigen.
6. In der Windows-Firewall eingehendes UDP auf Port 1646 erlauben. Sollen
   Geräte aus dem Internet senden, im Router UDP 1646 und gegebenenfalls den
   HTTP-Port an diesen Rechner weiterleiten.

Der Listener läuft, solange sein Fenster offen ist bzw. bis er auf der
Seite angehalten wird. Nach einem Neustart des Rechners muss er wieder
gestartet werden, zum Beispiel über die Windows-Aufgabenplanung mit
`startudp.bat` als Aktion „Beim Start“.

## 3. Linux mit Apache

### Mit dem Installationsskript

`deploy/linux/install.sh` richtet eine Installation unter
`/var/www/html/iot` ein (Debian/Ubuntu mit Apache und systemd). Als root aus
dem entpackten Paket starten:

```sh
sh deploy/linux/install.sh
```

Das Skript

- prüft PHP-Version und Erweiterungen,
- kopiert `utx_server/` nach `/var/www/html/iot` und setzt Besitzer und Rechte,
- schreibt `sw/local.php` mit der passenden `user_hook_url`,
- erzeugt bei einer neuen Installation ein Admin-Passwort und legt es, nur für
  root lesbar, im Sicherungsordner als `admin-password.txt` ab,
- installiert die Apache-Konfiguration `utx-iot.conf` und den Dienst
  `udpserver.service` und startet beide.

Ist unter `/var/www/html/iot` schon eine Installation vorhanden, wird sie nach
`/root/utx-v1-backup-<Zeit>/` gesichert; Geräte mit ihren Schlüsseln und das
Admin-Passwort werden übernommen, Sessions nicht (die Geräte bauen sie von
selbst neu auf), die bisherigen Logs bleiben in der Sicherung.

Für einen anderen Pfad oder Dienstnamen die drei Dateien `install.sh`,
`udpserver.service` und `utx-iot.conf` vor dem Start anpassen; der Pfad
`/var/www/html/iot` steht dort ausgeschrieben.

### Von Hand

1. `utx_server/` in das Webverzeichnis kopieren, z. B. nach
   `/var/www/html/iot`.
2. Besitzer und Rechte: Der Code gehört `root:www-data` und ist für die
   Gruppe nur lesbar; `data/` und `user/data/` gehören `www-data`.

   ```sh
   chown -R root:www-data /var/www/html/iot
   find /var/www/html/iot -type d -exec chmod 750 {} +
   find /var/www/html/iot -type f -exec chmod 640 {} +
   chown -R www-data:www-data /var/www/html/iot/data /var/www/html/iot/user/data
   sh deploy/linux/user-permissions.sh /var/www/html/iot
   ```

   Das letzte Skript macht `user/data/` für die Gruppe `www-data` schreibbar
   (Ordner `2775`, Dateien `0664`), damit sich die Messdateien auch per SFTP
   abholen lassen.
3. Apache: `deploy/linux/utx-iot.conf` nach
   `/etc/apache2/conf-available/` kopieren und den Pfad darin anpassen, dann

   ```sh
   a2enconf utx-iot
   apache2ctl configtest
   systemctl reload apache2
   ```

   Die Datei sperrt `data/`, `sw/` und `user/data/` und lässt
   `user/sw/user_hook.php` nur lokal zu. Sie setzt `AllowOverride None`; die
   `.htaccess`-Dateien des Pakets werden damit nicht gebraucht.
4. `sw/local.php` anlegen ([4. Konfiguration](#4-konfiguration)) und das
   Admin-Passwort setzen. Der Befehl schreibt den Hash nach `sw/local.php`;
   danach muss der Webserver die Datei lesen können:

   ```sh
   cd /var/www/html/iot
   php sw/manage.php password < /root/password.txt
   chown root:www-data sw/local.php
   chmod 640 sw/local.php
   ```

5. UDP-Listener als Dienst: `deploy/linux/udpserver.service` nach
   `/etc/systemd/system/` kopieren, Pfade anpassen, dann

   ```sh
   systemctl daemon-reload
   systemctl enable --now udpserver.service
   ```

6. In der Firewall UDP 1646 freigeben.

Läuft der Listener als Dienst, ihn mit `systemctl start/stop/restart
udpserver` steuern. Die Schaltflächen auf **Geräte & Logs** steuern den
Listener der Installation selbst, nicht den Dienst.

Der Listener läuft als Benutzer des Webservers (`www-data`; so steht es in
`udpserver.service`), weil ihm `data/` gehört. Wer ihn zum Ausprobieren von
Hand startet, tut das ebenfalls so, als root zum Beispiel mit
`runuser -u www-data -- php sw/udp_server.php`. Ein als root gestarteter
Listener legt in `data/` Dateien an, die der Webserver nicht mehr schreiben
kann.

## 4. Konfiguration

Die Vorgaben stehen in `sw/config.php`. Eigene Werte gehören in
`sw/local.php`; nur was dort steht, weicht von der Vorgabe ab. Als Vorlage
dient `sw/local.example.php`. Nach einer Änderung den UDP-Listener neu
starten; HTTP übernimmt sie mit der nächsten Anfrage.

```php
<?php
return [
    'user_hook_url' => 'http://127.0.0.1/utx_server/user/sw/user_hook.php',
];
```

| Einstellung | Vorgabe | Bedeutung |
|---|---:|---|
| `user_hook_url` | `http://127.0.0.1/utx_server/user/sw/user_hook.php` | Adresse der Auswertung (User-Webhook). **Muss zum Installationspfad passen**, sonst entstehen keine Messdateien. `null` schaltet den Webhook ab |
| `user_hook_token` | leer | Gemeinsames Geheimnis, wenn der Webhook auf einem anderen Rechner liegt ([Eigene Auswertung](Eigene_Auswertung.md#webhook-auf-einem-anderen-rechner)) |
| `udp_bind` | `0.0.0.0` | Adresse, auf der der UDP-Listener lauscht |
| `udp_port` | 1646 | UDP-Port |
| `file_dir` | `data/testdata` | Ordner mit den Dateien, die an Geräte gesendet werden dürfen |
| `blocks` | je 2400 | Blockgrößen für neu angelegte Geräte ([Betrieb](Betrieb.md#blockgrößen-je-gerät)) |
| `fragment_seconds` | 120 | Frist für einen in mehreren UDP-Paketen gesendeten Block; bei sehr langsamem NB-IoT z. B. 300 |
| `pending_seconds` | 60 | Frist zwischen Schlüsselaustausch und erstem Datenpaket |
| `session_seconds` | 0 | Höchstdauer einer Session in Sekunden; 0 = kein Zeitablauf |
| `log_bytes` | 4194304 | Größe, ab der eine Tages-Logdatei rotiert |
| `log_days` | 7 | Aufbewahrung der Tages-Logdateien |
| `log_discarded` | `true` | Verworfene Pakete protokollieren. Auf einem öffentlichen Server auf `false` setzen: Fremde Pakete erzeugen sonst Schreiblast |
| `testmode_active` | `false` | Testkommandos `@ A B C X` beantworten ([UTX-Protokoll, Abschnitt 7](UTX_crypto.md#7-payload-und-testpakete)); im Betrieb aus |
| `php_cli` | automatisch | Pfad zu PHP für das Starten des Listeners über die Seite, falls er nicht gefunden wird |
| `admin_password_hash` | leer | wird von `manage.php password` geschrieben |

Weitere Grenzen (`udp_packet`, `tcp_packet`, `max_block`, `max_fragments`,
`session_bytes`, `max_failures`) beschreibt das
[Serverprofil](Serverprofil.md#grenzen); sie müssen zu den Geräten passen und
werden normalerweise nicht geändert.

## 5. Geräte anlegen

Der Server nimmt nur Geräte an, die er kennt. Jedes Gerät hat

- eine **MAC**: seine acht Byte lange Geräte-ID als 16 Hexziffern, und
- einen **PSK**: seinen geheimen Schlüssel, 16 Byte als 32 Hexziffern.

Beides muss mit dem übereinstimmen, was im Gerät steht. Der PSK ist für jedes
Gerät ein eigener Zufallswert; einen gemeinsamen Schlüssel für mehrere Geräte
gibt es nicht.

**Über die Seite:** auf **Geräte & Logs** unter **Gerät provisionieren** MAC
und PSK eintragen und **Anlegen** drücken.

**Über die Kommandozeile** (der PSK kommt aus einer Datei):

```sh
php sw/manage.php enroll 0123456789abcdef < psk.txt
```

Unter Linux muss dieser Befehl als Benutzer des Webservers laufen, sonst
gehört der neue Geräteordner root und der Server kann ihn nicht benutzen. Als
root:

```sh
runuser -u www-data -- php sw/manage.php enroll 0123456789abcdef < psk.txt
```

Ein neuer Zufalls-PSK lässt sich zum Beispiel so erzeugen:

```sh
php -r "echo bin2hex(random_bytes(16)), PHP_EOL;"
```

Am Gerät werden außerdem die Adresse des Servers und der Transport
eingestellt: für UDP Rechnername oder IP und Port 1646, für HTTP die Adresse
von `utx.php`, z. B. `http://example.org/utx_server/utx.php`. Wie das geht,
steht in der Dokumentation des Geräts.

`php sw/manage.php enroll-test` legt ein Testgerät mit einem **öffentlich
bekannten** Schlüssel an (MAC `7c6fed93436c29ea`). Es dient nur zum Abgleich
mit den Testvektoren und gehört nicht auf einen öffentlich erreichbaren
Server.

## 6. Prüfen

1. `…/utx_server/index.php` zeigt die Startseite.
2. `…/utx_server/data/` und `…/utx_server/sw/config.php` liefern im Browser
   **403**. Wenn nicht, wertet Apache die `.htaccess`-Dateien nicht aus.
3. **Geräte & Logs** zeigt nach der Anmeldung den UDP-Listener als **LÄUFT**
   und das angelegte Gerät mit „Keine Session“.
4. Nach dem ersten Transfer des Geräts steht dort „Aktiv“ mit den Zählern TX
   und RX, die Logdatei des Tages enthält `SRequest`, `SReply`,
   `Data2Server-1`, `Server2Data-1`, und unter **Messdateien** liegen ein RX-
   und ein TX-Text.

Wenn etwas fehlt:

| Beobachtung | Ursache |
|---|---|
| Kein Eintrag im Gerätelog, aber unter **Verworfene Pakete** `unknown_device` | MAC nicht angelegt oder anders geschrieben |
| `SRequest`/`SReply` im Gerätelog, danach unter **Verworfene Pakete** `GCM-Tag` | PSK am Server und im Gerät verschieden |
| `user_hook_error` im Gerätelog, keine Messdateien | `user_hook_url` passt nicht zum Installationspfad, oder der Webhook ist von `127.0.0.1` aus nicht erreichbar |
| Gar nichts kommt an (UDP) | Listener läuft nicht, Firewall oder Portweiterleitung |

## 7. Aktualisieren

1. Den UDP-Listener anhalten.
2. Die Dateien des Servers ersetzen. **Bleiben müssen** `data/`, `user/data/`,
   `sw/local.php` und, falls vorhanden, `user/sw/local.php` sowie eigene
   Änderungen in `user/sw/user_hook.php`.
3. Den Listener starten.

Geräte, Schlüssel und laufende Sessions bleiben dabei erhalten; die Geräte
merken von der Aktualisierung nichts. Unter Linux erledigt `install.sh` diese
Schritte mit einer Sicherung der alten Installation; dabei beginnen die
Geräte eine neue Session.
