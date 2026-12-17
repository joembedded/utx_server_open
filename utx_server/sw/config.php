<?php

declare(strict_types=1);

// Vorgaben werden durch sw/local.php überschrieben. Längen sind Bytes, Zeiten Sekunden.
function utx_config(): array
{
    return array_replace([
        'version' => '1.0.2',
        'data_dir' => dirname(__DIR__) . '/data',
        'user_hook_url' => 'http://127.0.0.1/utx_server/user/sw/user_hook.php',
        'user_hook_token' => '',
        'udp_bind' => '0.0.0.0',
        'udp_port' => 1646,
        'udp_packet' => 800,
        'tcp_packet' => 65536,
        'max_block' => 262144,
        'max_fragments' => 512,
        // Datenbytes je Dateiblock, Vorgabe für stat/device.json ("blocks"); Richtung aus
        // Gerätesicht: down = Server -> Gerät, up = Gerät -> Server. 1 bis 15000.
        'blocks' => ['udp_down' => 2400, 'udp_up' => 2400, 'tcp_down' => 2400, 'tcp_up' => 2400],
        'fragment_seconds' => 120, // Gesamter UDP-Block ab Fragment 1; NB-IoT ggf. 300 setzen.
        'session_seconds' => 0, // ACTIVE ohne Zeitablauf; Daten-/Counterlimits bleiben wirksam.
        'pending_seconds' => 60, // READY: Frist ab Handshake bis zum ersten gültigen Datenpaket.
        'session_bytes' => 16777216,
        'max_failures' => 16,
        'log_bytes' => 4194304,
        'log_days' => 7,
        // TEST-DIAGNOSE: false deaktiviert ALLE discard-Logs (UDP und HTTP).
        // Unauthentifizierte Pakete erzeugen sonst Schreiblast: DoS-/Flooding-Risiko!
        'log_discarded' => true,
        'php_cli' => in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? PHP_BINARY
            : (PHP_OS_FAMILY === 'Windows'
                ? dirname(php_ini_loaded_file() ?: PHP_BINARY) . '/php.exe'
                : PHP_BINDIR . '/php'),
        'admin_password_hash' => '',
        'test_mac' => '7c6fed93436c29ea',
        'test_psk' => '000102030405060708090a0b0c0d0e0f',
        'test_http' => 'http://127.0.0.1/utx_server/utx.php',
        'test_udp_host' => '127.0.0.1',
        'test_udp_port' => 1646,
    ], is_file(__DIR__ . '/local.php') ? require __DIR__ . '/local.php' : []);
}
