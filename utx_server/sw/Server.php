<?php

declare(strict_types=1);

namespace Utx;

final class Server
{
    function __construct(public Store $store) {}

    /**
     * Verarbeitet genau ein Gerätepaket; die Paket-MAC wählt die Gerätesession.
     * Gibt Antworten unmittelbar zurück und löst alle Sperren vor dem Versand.
     * Kein Warten auf Folgepakete oder Bestätigungen des Geräts.
     */
    function handle(
        string $packet,
        string $transport,
        string $binding,
        ?string $mac = null,
        bool $start = false,
        ?string $remote = null
    ): array {
        return $this->store->access(
            fn() => $this->process($packet, $transport, $binding, $mac, $start, $remote)
        );
    }

    private function process(
        string $packet,
        string $transport,
        string $binding,
        ?string $mac,
        bool $start,
        ?string $remote
    ): array {
        $c = $this->store->c;
        $drop = fn(string $reason) => $this->store->discarded(
            $packet, $transport, $reason, $mac, $remote
        );
        if (strlen($packet) > $c[$transport === 'udp' ? 'udp_packet' : 'tcp_packet']
            || strlen($packet) < 4) {
            return $drop('packet_length');
        }
        $hello = strlen($packet) === 44 && substr($packet, 0, 4) === "\x40\0\0\0";
        if (strlen($packet) < 12 || !(ord($packet[0]) & 0x40)) {
            return $drop('missing_mac');
        }
        $mac = bin2hex(substr($packet, 4, 8));
        // Exklusive Gerätesperre: HTTP-Worker und UDP dürfen Counter nie parallel ändern.
        return $this->store->lock($mac, function ($dir) use (
            $packet, $transport, $binding, $hello, $mac, $start, $c, $remote
        ) {
            $drop = fn(string $reason) => $this->store->discarded(
                $packet, $transport, $reason, $mac, $remote
            );
            $path = $dir . '/session/current.json';
            $s = Store::read($path);
            $out = [];
            $response = null;
            $plain = null;
            $hookUsed = false;
            try {
                if ($hello) {
                    // Ein neuer Geräte-Public-Key ersetzt die bisherige Session dieser MAC.
                    // The same handshake never resets counters, even on another transport.
                    if (!$start || ($s && ($s['hello_hash'] ?? '') === hash('sha256', $packet))) {
                        return $drop('repeated_hello');
                    }
                    $device = Store::read($dir . '/stat/device.json');
                    // Blockgrößen mit den Vorgaben ergänzen, damit sie in der Gerätedatei stehen.
                    // Ein falscher Wert dort darf das Gerät nicht aussperren.
                    try {
                        $this->store->blocks($dir);
                    } catch (\Throwable $e) {
                        $this->store->log($dir, ['event' => 'device_invalid', 'reason' => $e->getMessage()]);
                    }
                    $private = random_bytes(32);
                    try {
                        $public = sodium_crypto_scalarmult_base($private);
                        $key = Protocol::derive(
                            $private, substr($packet, 12), Protocol::hex($device['psk'], 16)
                        );
                    } finally {
                        sodium_memzero($private);
                    }
                    $s = Protocol::state($key, $mac, $transport);
                    sodium_memzero($key);
                    $s['binding'] = $binding;
                    $s['log_id'] = bin2hex(random_bytes(6));
                    $s['hello_hash'] = hash('sha256', $packet);
                    $out = ["\xc0\0\0\0" . hex2bin($mac) . $public];
                    Store::write($path, $s);
                    $this->store->log($dir, Protocol::describe($packet) + [
                        'transport' => $transport,
                        'session_id' => $s['log_id'],
                        'session_status' => 'READY',
                        'packet_hex' => bin2hex($packet),
                    ]);
                } else {
                    if (!$s) return $drop('missing_session');
                    $previousTransport = $s['transport'];
                    $previousBinding = $s['binding'];
                    // Ablauf wird wie beim Aufräumlauf als 'expired' im Gerätelog erfasst.
                    // Für das verspätete Paket selbst wird keine Antwort erzeugt.
                    if ($this->store->expireSession($dir, $s, 'request')) return [];
                    // Use this request's limits; persist routing only after GCM succeeds.
                    $s['transport'] = $transport;
                    $parts = Protocol::receive($s, $packet, $c, $plain);
                    $s['binding'] = $binding;
                    if ($parts === null && $s['block'] === null) $drop('fragment_discarded');
                    // RX vor dem externen Aufruf sichern, auch bei Timeout oder Neustart.
                    Store::write($path, $s);
                    $payload = $parts === null ? null : Protocol::join($parts);
                    $this->store->log($dir, Protocol::describe($packet, $plain) + [
                        'transport' => $transport,
                        'session_id' => $s['log_id'],
                        'session_status' => 'ACTIVE',
                        'packet_hex' => bin2hex($packet),
                        'complete' => $parts !== null,
                    ] + self::payloadLogFields($payload));
                    if ($parts !== null) {
                        $command = null;
                        $pending = function (int $prefixBytes) use ($dir, $s, &$command, $payload) {
                            $command = ServerCommand::pending($this->store, $dir, $s, $prefixBytes, $payload);
                            return $command === null ? '' : ServerCommand::wire($command);
                        };
                        $hook = function (string $request) use ($dir, $s, &$hookUsed) {
                            $hookUsed = true;
                            return $this->hookReply($dir, $s, $request);
                        };
                        $response = Protocol::response($parts, $s, $c, $pending, $c['user_hook_url'] === null ? null : $hook);
                        if ($response !== null) {
                            $out = Protocol::send(
                                $s, $response, $c, true, fn($state) => Store::write($path, $state)
                            );
                            // Ein Auftrag zählt einmal pro vollständiger Antwort, nicht pro UDP-Fragment.
                            if ($command !== null) ServerCommand::consume($dir, $command);
                        }
                    }
                }
                foreach ($out as $i => $p) {
                    // Bei TX loggen wir exakt die Payload dieses Pakets, auch bei Fragmenten.
                    $payloadFields = isset($response[$i])
                        ? self::payloadLogFields($response[$i]) : [];
                    $this->store->log($dir, Protocol::describe($p, $response[$i] ?? null) + [
                        'transport' => $transport,
                        'session_id' => $s['log_id'],
                        'session_status' => $s['active'] ? 'ACTIVE' : 'READY',
                        'packet_hex' => bin2hex($p),
                    ] + $payloadFields);
                }
                if ($hookUsed && $out) {
                    // Genau eine TX-Meldung je Block mit dem Ereignis des ersten Pakets.
                    $this->notifyHook($s, 'Server2Data-' . ($s['tx'] - count($out) + 1), Protocol::join($response));
                }
                return $out;
            } catch (UserHookException $e) {
                // Ein nicht gespeicherter Upload darf nicht als empfangen quittiert werden.
                // Bei TX ist die Antwort bereits reserviert und wird trotzdem versendet.
                $this->store->log($dir, [
                    'event' => 'user_hook_error', 'session_id' => $s['log_id'],
                    'reason' => $e->getMessage(),
                ]);
                return $out;
            } catch (\Throwable $e) {
                // Preserve authenticated RX progress and every reserved TX counter even on failure.
                if (!$hello && $s) {
                    if ($plain === null) {
                        $s['transport'] = $previousTransport;
                        $s['binding'] = $previousBinding;
                    }
                    $s['failures']++;
                    if ($this->store->expireSession($dir, $s, 'request')) {
                        return $drop($e->getMessage());
                    }
                    Store::write($path, $s);
                }
                return $drop($e->getMessage()); // No plaintext protocol errors.
            }
        }) ?? $this->store->discarded($packet, $transport, 'unknown_device', $mac, $remote);
    }

    private function hookReply(string $dir, array $s, string $request): ?string
    {
        $text = $this->notifyHook($s, 'Data2Server-' . $s['rx'], $request);
        if ($text === null) return null;
        $blocks = $this->store->blocks($dir);
        $text = ServerCommand::limitUploads($text, min($blocks['udp_up'], $blocks['tcp_up']));
        $wire = ServerCommand::wire(['command' => $text]);
        if (strlen($wire) > Store::replyLimit($blocks, $s['transport'])) {
            $this->store->log($dir, ['event' => 'user_hook_error', 'reason' => 'reply_limit']);
            return null;
        }
        return $wire;
    }

    private function notifyHook(array $s, string $event, string $payload): ?string
    {
        try {
            return UserHook::post($this->store->c, $s['mac'], $s['log_id'], $s['transport'], $event, $payload);
        } catch (\Throwable $e) {
            throw new UserHookException($event . ': ' . $e->getMessage(), 0, $e);
        }
    }

    private static function payloadLogFields(?string $payload): array
    {
        // JSON requires UTF-8; payload_b64 preserves the original bytes in both directions.
        $text = $payload === null ? null : json_decode(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        return [
            'payload_b64' => $payload === null ? null : base64_encode($payload),
            'payload_str' => $text,
        ];
    }
}
