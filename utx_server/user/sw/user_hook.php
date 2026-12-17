<?php
declare(strict_types=1);

namespace Utx;

// 256 KiB Nutzlast plus Base64-Kodierung und Platz für die JSON-Metadaten.
const MAX_PAYLOAD_BYTES = 262144;
const MAX_REQUEST_BYTES = 349528 + 1024;
// Je Gerät: Stand der zuletzt empfangenen *.utd-Datei (PayloadText::decode).
const UTD_STATE_FILE = 'utd-state.json';

require_once __DIR__ . '/PayloadText.php';

/** Eigene Auswertung hier ergänzen. Rückgabe z. B. 'help' oder null. */
function userCommand(string $mac, string $payload): ?string
{
    return null;
}

function savePayload(array $request, string $root): ?string
{
    foreach (['mac', 'session_id', 'event', 'transport', 'payload_b64'] as $field) {
        if (!is_string($request[$field] ?? null)) throw new \InvalidArgumentException();
    }
    $mac = strtolower($request['mac']);
    if (!preg_match('/^[a-f0-9]{16}$/D', $mac)
        || !preg_match('/^[a-f0-9]{12}$/D', $request['session_id'])
        || !preg_match('/^(Data2Server|Server2Data)-[1-9][0-9]{0,8}$/D', $request['event'])
        || !in_array($request['transport'], ['http', 'udp'], true)) {
        throw new \InvalidArgumentException();
    }
    $payload = base64_decode($request['payload_b64'], true);
    if ($payload === false || $payload === '' || strlen($payload) > MAX_PAYLOAD_BYTES) {
        throw new \InvalidArgumentException();
    }
    $reply = str_starts_with($request['event'], 'Server2Data-');
    $dir = $root . '/' . $mac;
    // Stand der Logdatei (*.utd) dieses Geräts: ein Binärsatz kann über zwei F-Blöcke gehen.
    $stateFile = $dir . '/' . UTD_STATE_FILE;
    $state = $reply || !is_file($stateFile) ? null : json_decode((string)@file_get_contents($stateFile), true);
    $state = is_array($state) ? $state : null;
    $before = $state;
    $decoded = PayloadText::decode($payload, $reply, $state);
    if ($decoded !== null) {
        if (!is_dir($dir)) {
            // Linux inherits setgid from user/data. Apache may forbid setting it via chmod.
            $mask = umask(0002);
            try {
                if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new \RuntimeException('Geräteverzeichnis nicht schreibbar');
                }
            } finally {
                umask($mask);
            }
        }
        if (is_link($dir)) throw new \RuntimeException('Ungültiges Geräteverzeichnis');
        $now = time();
        $name = gmdate('Y-m-d', $now) . '-payload-' . ($reply ? 'TX' : 'RX') . '-' . bin2hex(random_bytes(8)) . '.txt';
        $text = 'UTC: ' . gmdate('c', $now) . "\nSession: " . $request['session_id']
            . "\nEreignis: " . $request['event'] . "\nTransport: " . $request['transport']
            . "\nGeltung: vollständiger Anwendungsblock (ggf. aus mehreren UDP-Fragmenten).\n\n" . $decoded;
        if (file_put_contents($dir . '/' . $name, $text, LOCK_EX) !== strlen($text)) {
            throw new \RuntimeException('Payload-Text nicht schreibbar');
        }
        if (!chmod($dir . '/' . $name, 0664)) throw new \RuntimeException('Dateirechte nicht gesetzt');
        if (!$reply && $state !== null && $state !== $before) {
            file_put_contents($stateFile, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
            @chmod($stateFile, 0664);
        }
    }
    return $reply ? null : userCommand($mac, $payload);
}

if (PHP_SAPI === 'cli') return;

header('Content-Type: application/json');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
// Ohne separat konfiguriertes Geheimnis nur direkte lokale Aufrufe zulassen.
$config = is_file(__DIR__ . '/local.php') ? require __DIR__ . '/local.php' : [];
$token = $config['token'] ?? '';
if ($token === ''
    ? !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    : !hash_equals($token, $_SERVER['HTTP_X_UTX_TOKEN'] ?? '')) {
    http_response_code(403);
    exit;
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    http_response_code(415);
    exit;
}
try {
    $body = file_get_contents('php://input', false, null, 0, MAX_REQUEST_BYTES + 1);
    if (strlen($body) > MAX_REQUEST_BYTES) {
        http_response_code(413);
        exit;
    }
    $request = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($request)) throw new \InvalidArgumentException();
    $command = savePayload($request, dirname(__DIR__) . '/data');
    echo json_encode(['command' => $command], JSON_THROW_ON_ERROR);
} catch (\InvalidArgumentException | \JsonException $e) {
    http_response_code(400);
} catch (\Throwable $e) {
    error_log('UTX User-Hook: ' . $e->getMessage());
    http_response_code(500);
}
