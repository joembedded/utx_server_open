<?php

declare(strict_types=1);

namespace Utx;

/** Ein gemeinsamer Auftrag pro Gerät, geschützt durch Store::lock(). */
final class ServerCommand
{
    const FILE = '/servercmd.json';

    static function normalize(mixed $value): array
    {
        if (is_array($value) && isset($value['file'])) $value += ['command' => '', 'remaining' => 0];
        if (!is_array($value) || !isset($value['command'], $value['remaining'])
            || !is_string($value['command']) || !is_int($value['remaining'])) {
            throw new \RuntimeException('servercmd: command muss Text und remaining eine ganze Zahl sein.');
        }
        if (strlen($value['command']) > 65535 || preg_match('/[^\x20-\x7f]/', $value['command'])) {
            throw new \RuntimeException('servercmd: maximal 65535 ASCII-Bytes im Bereich 0x20 bis 0x7F erlaubt (keine Steuerzeichen unter Leerzeichen).');
        }
        if ($value['remaining'] > 0 && $value['command'] === '') {
            throw new \RuntimeException('servercmd: Ein aktives Kommando darf nicht leer sein.');
        }
        $out = [
            'command' => $value['command'],
            'remaining' => max(0, $value['remaining']),
            'status' => $value['remaining'] > 0 ? 'pending' : 'done',
        ];
        if (array_key_exists('ack', $value)) { LoggerWire::ack($value['ack']); $out['ack'] = $value['ack']; }
        if (isset($value['file'])) {
            $file = $value['file'];
            if (is_string($file)) $file = ['name' => $file];
            if (!is_array($file)) throw new \RuntimeException('file muss ein Dateiname oder Objekt sein.');
            $file += ['crc' => true, 'ack' => null];
            LoggerWire::filename($file['name'] ?? null);
            LoggerWire::ack($file['ack']);
            // block_size is optional: the device's own block size (stat/device.json) is the
            // default and the upper bound, a smaller value sends smaller blocks.
            $size = $file['block_size'] ?? null;
            if (!is_bool($file['crc']) || ($size !== null && (!is_int($size) || $size < 1 || $size > Store::BLOCK_MAX))) {
                throw new \RuntimeException('file.crc muss boolesch und block_size, falls angegeben, eine ganze Zahl von 1 bis ' . Store::BLOCK_MAX . ' sein.');
            }
            if ($size === null) unset($file['block_size']);
            $out['file'] = array_intersect_key($file, array_flip(['name', 'crc', 'ack', 'block_size']));
            // Transfer state is server-owned; save() accepts it only from the current stored revision.
            if (isset($value['transfer']) && is_array($value['transfer'])) $out['transfer'] = $value['transfer'];
        }
        return $out;
    }

    // Auch fehlerhafte Dateien bleiben im Editor sichtbar und reparierbar.
    private static function snapshot(string $dir): array
    {
        $path = $dir . self::FILE;
        clearstatcache(true, $path);
        $raw = is_file($path) ? file_get_contents($path) : '';
        if ($raw === false) throw new \RuntimeException('servercmd nicht lesbar.');
        return [
            'json' => $raw === '' ? "{\n    \"command\": \"help\",\n    \"remaining\": 0,\n    \"status\": \"done\"\n}" : $raw,
            'revision' => hash('sha256', $raw),
        ];
    }

    static function load(Store $store, string $mac): array
    {
        return $store->lock($mac, fn($dir) => self::snapshot($dir))
            ?? throw new \RuntimeException('Gerät ist auf dieser Serverinstallation nicht registriert.');
    }

    static function save(Store $store, string $mac, string $json, string $revision): void
    {
        $value = self::normalize(json_decode($json, true, 32, JSON_THROW_ON_ERROR));
        $saved = $store->lock($mac, function ($dir) use ($store, $value, $revision) {
            if (!hash_equals(self::snapshot($dir)['revision'], $revision)) {
                throw new \RuntimeException('servercmd wurde inzwischen geändert oder heruntergezählt. Bitte Datei neu laden.');
            }
            try { $old = Store::read($dir . self::FILE); } catch (\Throwable $e) { $old = null; }
            // Removing transfer from the editor explicitly starts the file again.
            $keep = isset($value['transfer']) && ($old['file'] ?? null) === ($value['file'] ?? null);
            unset($value['transfer']);
            if ($keep && isset($old['transfer'])) $value['transfer'] = $old['transfer'];
            if (isset($value['file'])) self::source($store, $value['file']['name']);
            Store::write($dir . self::FILE, $value);
            return true;
        });
        if (!$saved) throw new \RuntimeException('Gerät ist auf dieser Serverinstallation nicht registriert.');
    }

    /** Nur innerhalb der Gerätesperre. Defekte/zu große Aufträge verhindern keine Basisantwort. */
    static function pending(Store $store, string $dir, array $s, int $prefixBytes = 0, string $request = ''): ?array
    {
        try {
            $raw = Store::read($dir . self::FILE);
            if ($raw === null) return null;
            $value = self::normalize($raw);
            $c = $store->c;
            $capacity = $c[$s['transport'] === 'udp' ? 'udp_packet' : 'tcp_packet'] - 28;
            // Transport limit and the device's receive buffer (its block size plus 10 %).
            $blocks = $store->blocks($dir);
            $limit = min($c['max_block'], $capacity * ($s['transport'] === 'udp' ? $c['max_fragments'] : 1),
                Store::replyLimit($blocks, $s['transport']));
            if (isset($value['file']) && ($value['transfer']['status'] ?? 'pending') !== 'done') {
                // A failed file remains visible and blocks commands that might use an incomplete image.
                if (($value['transfer']['status'] ?? '') === 'failed') return null;
                $block = $blocks[($s['transport'] === 'udp' ? 'udp' : 'tcp') . '_down'];
                $value = self::pendingFile($store, $dir, $value, $request, $prefixBytes, $limit, $block);
                if ($value === null || isset($value['_wire'])) return $value;
                // The file is confirmed: its queued command follows, limited like every command.
            }
            if ($value['remaining'] <= 0) {
                if ($value !== $raw) Store::write($dir . self::FILE, $value);
                return null;
            }
            $value['_command'] = self::limitUploads($value['command'], min($blocks['udp_up'], $blocks['tcp_up']));
            if ($prefixBytes + strlen(self::wire($value)) > $limit) {
                throw new \RuntimeException('servercmd passt nicht in die Antwort (Transport oder Empfangspuffer des Geräts).');
            }
            return $value;
        } catch (\Throwable $e) {
            $store->log($dir, ['event' => 'servercmd_invalid', 'reason' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * "app run FILE POS0 MAXBYTES" in a command string makes the device send a file range:
     * MAXBYTES is cut to the device's upload block size. The stored command stays as written.
     * Which transport the device will use is not known here, so the smaller size counts.
     */
    static function limitUploads(string $command, int $max): string
    {
        return implode('|', array_map(function (string $part) use ($max) {
            if (!preg_match('/^(\s*app\s+run\s+\S+\s+\d+\s+)(\d+)(\s*)$/D', $part, $m)) return $part;
            return (strlen($m[2]) > 9 || (int)$m[2] > $max) ? $m[1] . $max . $m[3] : $part;
        }, explode('|', $command)));
    }

    static function wire(array $value): string
    {
        if (isset($value['_wire'])) return $value['_wire'];
        $command = $value['_command'] ?? $value['command'];
        return 'z' . pack('n', strlen($command)) . $command . LoggerWire::ack($value['ack'] ?? null);
    }

    /** Vor Netzwerk-I/O dauerhaft verbrauchen: maximal N Sendeversuche, keine Empfangsquittung. */
    static function consume(string $dir, array $value): void
    {
        if (!isset($value['_wire'])) $value['remaining']--;
        Store::write($dir . self::FILE, self::normalize($value));
    }

    private static function source(Store $store, string $name): string
    {
        $root = realpath($store->c['file_dir'] ?? $store->c['data_dir'] . '/testdata');
        $path = $root === false ? false : realpath($root . '/' . LoggerWire::filename($name));
        if ($path === false || dirname($path) !== $root || !is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Transferdatei nicht lesbar im Verzeichnis data/testdata: ' . $name);
        }
        return $path;
    }

    private static function pendingFile(Store $store, string $dir, array $value, string $request, int $prefix, int $limit, int $block): ?array
    {
        $file = $value['file'];
        // Data bytes per block: the device's size for this transport, or less if the job says so.
        $size = min($file['block_size'] ?? $block, $block);
        $path = self::source($store, $file['name']);
        $handle = fopen($path, 'rb');
        if (!$handle) throw new \RuntimeException('Transferdatei nicht lesbar.');
        try {
            if (!flock($handle, LOCK_SH)) throw new \RuntimeException('Transferdatei nicht sperrbar.');
            $length = fstat($handle)['size'];
            if ($length > 0xffffffff) throw new \RuntimeException('Datei überschreitet uint32.');
            $hash = hash_init('sha256'); hash_update_stream($hash, $handle); $fingerprint = hash_final($hash);
            rewind($handle);
            $hash = hash_init('crc32b'); hash_update_stream($hash, $handle);
            $crc = $file['crc'] ? (~hexdec(hash_final($hash)) & 0xffffffff) : 0xffffffff;
            $state = $value['transfer'] ?? [
                'status' => 'pending', 'offset' => 0, 'awaiting' => false, 'sent_bytes' => 0,
                'errors' => 0, 'attempts' => 0, 'rejected' => 0, 'request' => '',
                'updated' => time(), 'sha256' => $fingerprint,
                'length' => $length, 'crc32' => sprintf('%08x', $crc),
            ];
            if ($state['sha256'] !== $fingerprint) return self::failFile($dir, $value, $state, 'Quelldatei während des Transfers geändert.');
            if ($state['awaiting'] && time() - $state['updated'] > 3600) return self::failFile($dir, $value, $state, 'Eine Stunde ohne Dateifortschritt.');
            // The firmware repeats an unanswered transfer byte for byte (new counters only): the
            // device has not seen our reply, so its status bits still belong to the block before.
            // Same request, same reply. A new transfer always differs (RUNTIME_SEC in S).
            $digest = hash('sha256', $request);
            $repeat = $state['awaiting'] && ($state['request'] ?? '') === $digest;
            if ($state['awaiting'] && !$repeat) {
                $status = LoggerWire::status($request);
                if ($status & 0x10) {
                    $state['errors']++;
                    $state['rejected'] = ($state['rejected'] ?? 0) + 1;
                    // Not caused by packet loss: the device cannot take the data (file system
                    // busy or full, wrong file). Bound it, every round costs device energy.
                    if ($state['rejected'] >= 16) return self::failFile($dir, $value, $state, '16 vom Gerät verworfene Blöcke.');
                    // The device takes a block that overlaps what it has, so the step back need
                    // not hit an earlier block boundary (the size may differ per transport).
                    $state['offset'] = $state['errors'] >= 2 ? 0 : max(0, $state['offset'] - $size);
                } elseif ($status & 0x08) {
                    $state['offset'] += $state['sent_bytes'];
                    $state['errors'] = 0; $state['attempts'] = 0;
                    if ($state['offset'] === $length) {
                        $state['status'] = 'done'; $state['awaiting'] = false; $state['updated'] = time();
                        $value['transfer'] = $state;
                        Store::write($dir . self::FILE, $value);
                        // The file confirmation may immediately release the queued command;
                        // pending() checks its size.
                        return $value['remaining'] <= 0 ? null : $value;
                    }
                }
            }
            if ($state['attempts'] >= 16) return self::failFile($dir, $value, $state, '16 Sendeversuche ohne bestätigten Fortschritt.');
            $ack = LoggerWire::ack($file['ack']);
            $n = min($size, $length - $state['offset']);
            if ($prefix + 19 + strlen($file['name']) + $n + strlen($ack) > $limit) {
                throw new \RuntimeException('Dateiblock passt nicht in die Antwort; block_size verkleinern.');
            }
            if (fseek($handle, $state['offset']) !== 0) throw new \RuntimeException('Dateiposition nicht lesbar.');
            $data = $n ? fread($handle, $n) : '';
            if ($data === false || strlen($data) !== $n) throw new \RuntimeException('Dateiblock unvollständig gelesen.');
            $value['_wire'] = LoggerWire::fileBlock($file['name'], $file['crc'] ? 0x10 : 0, $state['offset'], $length, $crc, $data) . $ack;
            $state['sent_bytes'] = $n; $state['awaiting'] = true; $state['attempts']++; $state['updated'] = time();
            $state['request'] = $digest;
            $value['transfer'] = $state;
            return $value;
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }

    private static function failFile(string $dir, array $value, array $state, string $reason): ?array
    {
        $state['status'] = 'failed'; $state['error'] = $reason;
        $value['transfer'] = $state; Store::write($dir . self::FILE, $value);
        return null;
    }
}
