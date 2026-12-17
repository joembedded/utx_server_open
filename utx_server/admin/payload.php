<?php
require_once dirname(__DIR__) . '/sw/web.php';
$c = admin();
try {
    $mac = (string)($_GET['mac'] ?? '');
    $name = (string)($_GET['file'] ?? '');
    if (!Utx\Store::isPayloadFile($name)) throw new RuntimeException();
    $root = realpath((new Utx\Store($c))->device($mac) . '/dyn');
    $path = $root === false ? false : realpath($root . '/' . $name);
    if ($path === false || dirname($path) !== $root || !is_file($path)) throw new RuntimeException();
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($path);
} catch (Throwable $e) {
    http_response_code(404);
    echo 'Payload-Text nicht verfügbar';
}
