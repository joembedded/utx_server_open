<?php

declare(strict_types=1);
require_once __DIR__ . '/sw/bootstrap.php';

// TCP bedeutet hier HTTP(S). Apache übernimmt Verbindungen und HTTP-Chunking.
// Kopfzeilen knapp halten: Das Modem der Geräte reicht per TCP höchstens zwei Segmente
// (2720 Byte samt Kopfzeilen) am Stück durch, ein Dateiblock soll dort hineinpassen.
header_remove('X-Powered-By');
header('Content-Type: application/octet-stream');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
$c = utx_config();
$store = new Utx\Store($c);
$remote = $_SERVER['REMOTE_ADDR'] ?? null;
// Frühe Größenprüfung plus begrenztes Lesen schützen auch bei fehlendem Content-Length.
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $c['tcp_packet'] + 4) {
    $store->discarded('', 'http', 'content_length_limit', null, $remote);
    http_response_code(413);
    exit;
}
$body = file_get_contents('php://input', false, null, 0, $c['tcp_packet'] + 5);
try {
    // Ein POST enthält genau BE32(Paketlänge) + ein UTX-Paket. Kein HTTP-Sessionheader.
    $packets = Utx\Protocol::unframe($body, $c['tcp_packet']);
    if (count($packets) !== 1) throw new RuntimeException('frame_count');
    $p = $packets[0];
    $start = strlen($p) === 44 && substr($p, 0, 4) === "\x40\0\0\0";
    $out = (new Utx\Server($store))->handle($p, 'http', '', null, $start, $remote);
    // Keine Anwendungspayload-Antwort und ungültige UTX-Pakete bleiben nach außen still.
    if (!$out) {
        http_response_code(204);
        exit;
    }
    // Erst nach persistierten Countern ausgeben. Antworten gehören zu diesem HTTP-Request.
    echo Utx\Protocol::frames($out);
} catch (Throwable $e) {
    $store->discarded($body, 'http', $e->getMessage(), null, $remote);
    http_response_code(204);
}
