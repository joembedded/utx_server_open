<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/bootstrap.php';

$c = utx_config();
$store = new Utx\Store($c);
$server = new Utx\Server($store);

// Die Sperre bleibt für die gesamte Prozesslaufzeit offen: genau ein Listener je Installation.
$lease = fopen($c['data_dir'] . '/udp-listener.lock', 'c+b');
if (!$lease || !flock($lease, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Listener bereits gestartet\n");
    exit(1);
}
$sock = stream_socket_server(
    'udp://' . $c['udp_bind'] . ':' . $c['udp_port'], $errno, $error, STREAM_SERVER_BIND
);
if (!$sock) {
    fwrite(STDERR, $error . "\n");
    exit(1);
}

// Die Instanzkennung schützt vor alten Stop-Befehlen. Sie ist keine UTX-Gerätesession.
// Geräteschlüssel und Counter liegen unabhängig vom Listener in session/current.json.
$generation = bin2hex(random_bytes(16));
$status = [
    'pid' => getmypid(),
    'instance' => $generation,
    'started' => gmdate('c'),
    'bind' => $c['udp_bind'],
    'port' => $c['udp_port'],
    'heartbeat' => time(),
];
Utx\Store::write($c['data_dir'] . '/udp-status.json', $status);
register_shutdown_function(function () use ($c, $generation) {
    $path = $c['data_dir'] . '/udp-status.json';
    if ((Utx\Store::read($path)['instance'] ?? '') === $generation) @unlink($path);
});

$lastGc = time();
stream_set_blocking($sock, false);
echo 'UTX-Server ' . $c['version'] . ' UDP ' . $c['udp_bind'] . ':' . $c['udp_port'] . "\n";
while (true) {
    // Zwischen Anfragen bleiben kooperatives Stoppen, Heartbeat und Aufräumen möglich.
    // Ein Fehler an den Statusdateien (gerade gelesen, halb geschrieben) darf den
    // Listener nicht beenden: ohne ihn bleibt jedes Gerät ohne Antwort.
    try {
        $command = Utx\Store::read($c['data_dir'] . '/udp-command.json');
        if (($command['instance'] ?? '') === $generation && ($command['action'] ?? '') === 'stop') {
            break;
        }
        if ($status['heartbeat'] !== time()) {
            $status['heartbeat'] = time();
            Utx\Store::write($c['data_dir'] . '/udp-status.json', $status);
        }
        if (time() - $lastGc >= 60) {
            $store->expire();
            $lastGc = time();
        }
    } catch (Throwable $e) {
        error_log('UTX UDP housekeeping failure: ' . $e->getMessage());
    }

    // Gemeinsamer Listener für alle Geräte, kein Warten auf eine Gerätebestätigung.
    // stream_select begrenzt das Warten zuverlässig auch unter Windows auf eine Sekunde.
    $read = [$sock];
    $write = null;
    $except = null;
    if (stream_select($read, $write, $except, 1) !== 1) continue;

    // Ein zusätzliches Byte macht Übergröße erkennbar. UDP hat keinen äußeren Längenrahmen.
    $packet = stream_socket_recvfrom($sock, $c['udp_packet'] + 1, 0, $remote);
    if ($packet === false) continue;
    $hello = strlen($packet) === 44 && substr($packet, 0, 4) === "\x40\0\0\0";
    $binding = $remote;
    try {
        $out = $server->handle($packet, 'udp', $binding, null, $hello, $remote);
        // Ausschließlich an den Absender dieser Anfrage antworten, auch nach NAT-Portwechsel.
        foreach ($out as $p) {
            stream_socket_sendto($sock, $p, 0, $remote);
            if (count($out) > 2) usleep(2000); // Sendetakt für Fragmentserien, kein ACK-Warten.
        }
    } catch (Throwable $e) {
        $store->discarded($packet, 'udp', 'storage_failure', null, $remote);
        error_log('UTX UDP storage failure: ' . $e->getMessage());
    }
}
fclose($sock);
