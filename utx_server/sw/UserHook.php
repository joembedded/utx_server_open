<?php
declare(strict_types=1);
namespace Utx;

final class UserHookException extends \RuntimeException {}

/** Nur Anwendungsdaten und öffentliche Log-Metadaten an den User senden. */
final class UserHook
{
    static function post(array $c, string $mac, string $session, string $transport, string $event, string $payload): ?string
    {
        $url = $c['user_hook_url'];
        $token = $c['user_hook_token'];
        $target = parse_url($url);
        $local = in_array($target['host'] ?? '', ['127.0.0.1', '[::1]', 'localhost'], true);
        if (!$local && (($target['scheme'] ?? '') !== 'https' || $token === '')) {
            throw new \RuntimeException('Externer User-Hook benötigt HTTPS und Token');
        }
        $headers = ['Content-Type: application/json', 'Expect:'];
        if ($token !== '') $headers[] = 'X-UTX-Token: ' . $token;
        $body = json_encode([
            'mac' => $mac, 'session_id' => $session, 'transport' => $transport,
            'event' => $event, 'payload_b64' => base64_encode($payload),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $response = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 500, CURLOPT_TIMEOUT_MS => 1500,
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$response) {
                if (strlen($response) + strlen($chunk) > 4096) return 0;
                $response .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!curl_exec($ch)) throw new \RuntimeException('User-Hook cURL ' . curl_errno($ch));
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($status === 204) return null;
        if ($status !== 200) throw new \RuntimeException('User-Hook HTTP ' . $status);
        $result = json_decode($response, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($result) || !array_key_exists('command', $result)) {
            throw new \RuntimeException('User-Hook Antwortformat');
        }
        $command = $result['command'];
        if ($command !== null && (!is_string($command) || !preg_match('/^[ -~]{1,512}$/D', $command))) {
            throw new \RuntimeException('Ungültiges User-Kommando');
        }
        return $command;
    }
}
