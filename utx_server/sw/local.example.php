<?php
// Vorlage: nach local.php kopieren. Nur eintragen, was von sw/config.php abweicht.
// Alle Einstellungen: docs/Installation.md, Abschnitt 4.
return [
    // Adresse der Auswertung (User-Webhook). Muss zum Installationspfad passen.
    'user_hook_url' => 'http://127.0.0.1/utx_server/user/sw/user_hook.php',
    // Nur wenn der Webhook auf einem anderen Rechner liegt: HTTPS und dasselbe
    // Geheimnis wie dort in user/sw/local.php.
    'user_hook_token' => '',
    'udp_bind' => '0.0.0.0',
    'udp_port' => 1646,
    // Verworfene Pakete protokollieren. Auf einem öffentlichen Server false:
    // fremde Pakete erzeugen sonst Schreiblast. Danach den UDP-Listener neu starten.
    'log_discarded' => true,
    // 'fragment_seconds' => 300,           // nur für sehr langsame NB-IoT-Strecken
    // 'file_dir' => '/srv/utx-files',      // Ordner mit Dateien für Geräte (Vorgabe data/testdata)
    // 'php_cli' => 'C:/xampp/php/php.exe', // nur wenn der Listener sich nicht über die Seite starten lässt
    // 'admin_password_hash' wird von "php sw/manage.php password" eingetragen.
];
