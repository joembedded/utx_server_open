<?php

declare(strict_types=1);

namespace Utx;

final class Protocol
{
    // 28 Counterbits; Bit 31: Richtung, Bit 30: MAC vorhanden, Bits 29/28: Fragmentcode.
    const MAX = 0x0fffffff;
    const PROFILE = 'device-first-mac-v2';

    // Hex-Eingaben aus Provisionierung und Konfiguration streng auf Bytezahl prüfen.
    static function hex(string $hex, int $size): string
    {
        if (!preg_match('/^[a-fA-F0-9]{' . ($size * 2) . '}$/D', $hex)) {
            throw new \RuntimeException('Ungültiger Hexwert');
        }
        return hex2bin($hex);
    }

    // X25519 liefert das gemeinsame Geheimnis; der PSK bindet es an das bekannte Gerät.
    static function derive(string $private, string $public, string $psk): string
    {
        $z = sodium_crypto_scalarmult($private, $public);
        try {
            return hash_hkdf('sha256', $z, 16, 'utx', $psk);
        } finally {
            sodium_memzero($z);
        }
    }

    static function head(bool $reply, bool $mac, int $frag, int $counter): string
    {
        if ($counter < 0 || $counter > self::MAX || $frag < 0 || $frag > 3
            || (!$counter && $frag)) {
            throw new \RuntimeException('Headerbereich');
        }
        return pack(
            'N', ($reply ? 0x80000000 : 0) | ($mac ? 0x40000000 : 0) | ($frag << 28) | $counter
        );
    }

    // Richtung + Counter unterscheiden jede AES-GCM-Nonce unter demselben Schlüssel.
    // MAC-/Fragmentbits gehören nicht zur Nonce; Header und MAC sind als AAD geschützt.
    static function nonce(string $head): string
    {
        return str_repeat("\0", 8) . pack('N', unpack('N', $head)[1] & 0x8fffffff);
    }

    static function seal(
        string $key,
        string $id,
        bool $reply,
        int $counter,
        string $plain,
        int $frag = 0,
        bool $mac = false
    ): string {
        // AAD wird authentifiziert, bleibt aber lesbar. Nur die Payload wird verschlüsselt.
        $aad = self::head($reply, $mac, $frag, $counter) . ($mac ? $id : '');
        $cipher = openssl_encrypt(
            $plain, 'aes-128-gcm', $key, OPENSSL_RAW_DATA,
            self::nonce(substr($aad, 0, 4)), $tag, $aad, 16
        );
        if ($cipher === false) throw new \RuntimeException('GCM fehlgeschlagen');
        return $aad . $cipher . $tag;
    }

    // READY: Noch kein gültiges Gerätedatenpaket; beide Richtungscounter beginnen bei null.
    static function state(string $key, string $mac, string $transport, bool $reply = true): array
    {
        return [
            'profile' => self::PROFILE,
            'key' => bin2hex($key),
            'mac' => strtolower($mac),
            'transport' => $transport,
            'reply' => $reply,
            'tx' => 0,
            'rx' => 0,
            'bytes' => 0,
            'created' => microtime(true),
            'active' => false,
            'failures' => 0,
            'block' => null
        ];
    }

    static function check(array $s, array $c): void
    {
        if (self::sessionEndReason($s, $c) !== null) {
            throw new \RuntimeException('Session beendet');
        }
    }

    // Dieselben Regeln gelten beim Empfang, Versand und beim periodischen Aufräumen.
    // Stabile Ursachencodes erleichtern das Vergleichen der JSONL-Logs.
    static function sessionEndReason(array $s, array $c): ?string
    {
        if (($s['profile'] ?? '') !== self::PROFILE) return 'profile_mismatch';
        $seconds = $s['active'] ? $c['session_seconds'] : $c['pending_seconds'];
        if ($seconds > 0 && microtime(true) - $s['created'] > $seconds) {
            return $s['active'] ? 'session_timeout' : 'activation_timeout';
        }
        if ($s['bytes'] > $c['session_bytes']) return 'byte_limit';
        if ($s['failures'] >= $c['max_failures']) return 'failure_limit';
        return null;
    }

    // Rückgabe: vollständiger Klartextblock als Teileliste oder null (noch kein Block).
    // $plaintext liefert unabhängig davon den authentifizierten Klartext dieses Pakets.
    static function receive(array &$s, string $packet, array $c, ?string &$plaintext = null): ?array
    {
        $plaintext = null;
        self::check($s, $c);
        $len = strlen($packet);
        if ($len < 20 || $len > $c[$s['transport'] === 'udp' ? 'udp_packet' : 'tcp_packet']) {
            throw new \RuntimeException('Paketlänge');
        }
        $wire = unpack('N', $packet)[1];
        $counter = $wire & self::MAX;
        $frag = ($wire >> 28) & 3;
        $hasMac = (bool)($wire & 0x40000000);
        $n = $hasMac ? 12 : 4;
        // Alte Counter werden nie erneut angenommen. Lücken sind für Einzelpakete erlaubt.
        if ($len < $n + 16 || (bool)($wire & 0x80000000) === $s['reply'] || !$counter
            || $counter <= $s['rx'] || ($frag && $s['transport'] !== 'udp')
            || ($hasMac && substr($packet, 4, 8) !== hex2bin($s['mac']))) {
            throw new \RuntimeException('Header / Replay');
        }
        $plain = openssl_decrypt(
            substr($packet, $n, -16), 'aes-128-gcm', hex2bin($s['key']), OPENSSL_RAW_DATA,
            self::nonce(substr($packet, 0, 4)), substr($packet, -16), substr($packet, 0, $n)
        );
        if ($plain === false) throw new \RuntimeException('GCM-Tag');
        // Erst nach erfolgreicher Authentifizierung Counter, Aktivierung und Budget ändern.
        $plaintext = $plain; // Authenticated per-packet bytes, before fragment assembly.
        $s['rx'] = $counter;
        $s['active'] = true;
        $s['bytes'] += strlen($plain);
        if (!$s['reply']) $s['peer_confirmed'] = true;
        self::check($s, $c);
        // Gesamtfrist ab erstem gültigen Fragment, kein Leerlauf-Timeout pro Paket.
        // Weitere Fragmente verlängern sie nicht; Vorgabe 120 s, für langsames NB-IoT ggf. 300 s.
        if ($s['block'] && microtime(true) - $s['block']['started'] > $c['fragment_seconds']) {
            $s['block'] = null;
        }
        if ($frag === 0) {
            $s['block'] = null;
            return [$plain];
        }
        // FragCode 1 beginnt neu, 2 setzt fort, 3 beendet. Fragmente müssen lückenlos folgen.
        if ($frag === 1) {
            $s['block'] = [
                'parts' => [], 'size' => 0, 'last' => $counter - 1, 'started' => microtime(true)
            ];
        }
        if (!$s['block'] || $counter !== $s['block']['last'] + 1) {
            $s['block'] = null;
            return null;
        }
        $b = &$s['block'];
        // Base64 hält binäre Zwischenfragmente in der persistenten JSON-Datei verlustfrei.
        $b['parts'][] = base64_encode($plain);
        $b['size'] += strlen($plain);
        $b['last'] = $counter;
        if (count($b['parts']) > $c['max_fragments'] || $b['size'] > $c['max_block']) {
            $s['block'] = null;
            return null;
        }
        if ($frag === 3) {
            $parts = array_map('base64_decode', $b['parts']);
            $s['block'] = null;
            return $parts;
        }
        return null;
    }

    // Antwort in zulässige Paket-Payloads zerlegen. HTTP erlaubt keine UTX-Fragmentierung.
    static function parts(
        string $plain, array $s, array $c, int $size = 0, bool $mac = false
    ): array {
        $max = $c[$s['transport'] === 'udp' ? 'udp_packet' : 'tcp_packet'] - ($mac ? 28 : 20);
        $size = $size ?: $max;
        if ($size < 1 || $size > $max || strlen($plain) > $c['max_block']
            || ($s['transport'] !== 'udp' && strlen($plain) > $size)) {
            throw new \RuntimeException('Nutzlast zu groß');
        }
        return $plain === '' ? [''] : str_split($plain, $size);
    }

    /** Counter vor dem Verschlüsseln dauerhaft reservieren; nie nach Fehlern zurücksetzen. */
    static function send(
        array &$s, array $parts, array $c, bool $mac = false, ?callable $reserve = null
    ): array {
        self::check($s, $c);
        $count = count($parts);
        $size = array_sum(array_map('strlen', $parts));
        $max = $c[$s['transport'] === 'udp' ? 'udp_packet' : 'tcp_packet'] - ($mac ? 28 : 20);
        if (!$count || $count > $c['max_fragments'] || ($count > 1 && $s['transport'] !== 'udp')
            || $size > $c['max_block'] || max(array_map('strlen', $parts)) > $max) {
            throw new \RuntimeException('Ungültiger Sendeblock');
        }
        if ($s['tx'] + $count > self::MAX || $s['bytes'] + $size > $c['session_bytes']) {
            $s['failures'] = $c['max_failures'];
            throw new \RuntimeException('Neue Session erforderlich');
        }
        $first = $s['tx'] + 1;
        $s['tx'] += $count;
        $s['bytes'] += $size;
        // Durable reservation precedes encryption, including crash paths.
        if ($reserve) $reserve($s);
        $packets = [];
        foreach ($parts as $i => $p) {
            $packets[] = self::seal(
                hex2bin($s['key']), hex2bin($s['mac']), $s['reply'], $first + $i, $p,
                $count === 1 ? 0 : ($i === 0 ? 1 : ($i === $count - 1 ? 3 : 2)), $mac
            );
        }
        // Device sent its proof; delivery and peer proof still require a reply.
        if (!$s['reply']) $s['active'] = true;
        return $packets;
    }

    /** Public packet metadata; plaintext must come from successful authentication or the sender. */
    static function describe(string $packet, ?string $plain = null): array
    {
        $wire = unpack('N', $packet)[1];
        $counter = $wire & self::MAX;
        $reply = (bool)($wire & 0x80000000);
        $frag = ($wire >> 28) & 3;
        $type = $counter === 0
            ? ($reply ? 'SReply' : 'SRequest')
            : ($reply ? 'Server2Data' : 'Data2Server');
        return [
            'event' => $type . ($counter ? '-' . $counter : ''),
            'type' => $type,
            'direction' => $reply ? 'Server -> Device' : 'Device -> Server',
            'counter' => $counter,
            'frag' => $frag,
            'with_mac' => (bool)($wire & 0x40000000),
            'packet_bytes' => strlen($packet),
            'payload_bytes' => $counter ? ($plain === null ? null : strlen($plain)) : 0,
            'wire_byte_hex' => $plain === null || $plain === '' ? null : bin2hex($plain[0]),
            'wire_byte' => $plain !== null && $plain !== ''
                && ord($plain[0]) >= 32 && ord($plain[0]) <= 126 ? $plain[0] : null,
            'public_key_bytes' => $counter === 0 ? 32 : null
        ];
    }

    // Blöcke werden unverändert zusammengesetzt; ihr Wire-Byte steht nur am Anfang des
    // gesamten Blocks. Folgefragmente tragen keine eigenen Kennzeichnungen.
    static function join(array $parts): string
    {
        return implode('', $parts);
    }

    static function response(
        array $parts, array $s, array $c, ?callable $timestampSuffix = null, ?callable $hook = null
    ): ?array {
        // Jede vollständige Anfrage wird ausschließlich vom User-Modul ausgewertet.
        $reply = userhandle(self::join($parts), $timestampSuffix, $hook, $c['testmode_active'] ?? null);
        if ($reply === null) return null;

        // Transport- und Blocklimits gelten unabhängig vom Anwendungskommando.
        $capacity = $c[$s['transport'] === 'udp' ? 'udp_packet' : 'tcp_packet'] - 28;
        $limit = min($c['max_block'], $capacity * ($s['transport'] === 'udp' ? $c['max_fragments'] : 1));
        if (strlen($reply) > $limit) return null;
        return self::parts($reply, $s, $c, 0, true);
    }

    // HTTP transportiert UTX-Pakete mit einem zusätzlichen 4-Byte-Big-Endian-Längenrahmen.
    static function frames(array $packets): string
    {
        return implode('', array_map(fn($p) => pack('N', strlen($p)) . $p, $packets));
    }

    static function unframe(string $body, int $max): array
    {
        $out = [];
        while ($body !== '') {
            if (strlen($body) < 4) throw new \RuntimeException('Unvollständiger Längenrahmen');
            $n = unpack('N', $body)[1];
            if ($n < 20 || $n > $max || strlen($body) < $n + 4) {
                throw new \RuntimeException('Längenrahmen');
            }
            $out[] = substr($body, 4, $n);
            $body = substr($body, $n + 4);
        }
        return $out;
    }
}
