<?php

declare(strict_types=1);

namespace Utx;

final class Store
{
    private int $accessDepth = 0;

    function __construct(public array $c)
    {
        self::mkdir($c['data_dir']);
    }

    /** Gemeinsame Wartungssperre: Anfragen parallel, Reset exklusiv. Datei nie löschen. */
    function access(callable $fn, bool $exclusive = false): mixed
    {
        if ($this->accessDepth) return $fn();
        $f = fopen($this->c['data_dir'] . '/maintenance.lock', 'c+b');
        if (!$f || !flock($f, $exclusive ? LOCK_EX : LOCK_SH)) {
            throw new \RuntimeException('Wartungssperre');
        }
        $this->accessDepth++;
        try {
            return $fn();
        } finally {
            $this->accessDepth--;
            flock($f, LOCK_UN);
            fclose($f);
        }
    }

    // Explizite Wartungsaktion. Reguläre Paketverarbeitung ruft diese Methode nie auf.
    function reset(): void
    {
        $this->access(function () {
            // Nur die festen Nutzdatenbäume löschen; Symlinks nicht verfolgen.
            $remove = function (string $path) use (&$remove): void {
                if (is_link($path) || is_file($path)) {
                    if (!unlink($path)) throw new \RuntimeException('Datei nicht gelöscht');
                } elseif (is_dir($path)) {
                    foreach (new \FilesystemIterator($path) as $entry) {
                        $remove($entry->getPathname());
                    }
                    if (!rmdir($path)) throw new \RuntimeException('Verzeichnis nicht gelöscht');
                }
            };
            // Vorhandene Testerzustände erkennen dadurch den Reset ihrer Serverdaten.
            self::write(
                $this->c['data_dir'] . '/reset-version.json', ['id' => bin2hex(random_bytes(16))]
            );
            foreach (['var', 'rejected'] as $tree) $remove($this->c['data_dir'] . '/' . $tree);
        }, true);
    }

    // Bei Verwerfungen nur Metadaten loggen: Klartext kann unauthentifiziert sein.
    function discarded(
        string $packet,
        string $transport,
        string $reason,
        ?string $mac = null,
        ?string $remote = null
    ): array {
        // BEGIN TEST-DIAGNOSE: zentral über log_discarded=false abschalten.
        // Auch unbekannte Absender schreiben hier: trotz Rotation DoS-/Flooding-Risiko!
        if ($this->c['log_discarded']) {
            try {
                $this->access(function () use ($packet, $transport, $reason, $mac, $remote) {
                    $root = $this->c['data_dir'] . '/rejected';
                    self::mkdir($root);
                    $f = fopen($root . '/log.lock', 'c+b');
                    if (!$f || !flock($f, LOCK_EX)) throw new \RuntimeException('Log-Sperre');
                    try {
                        $this->log($root, [
                            'event' => 'discard',
                            'transport' => $transport,
                            'reason' => $reason,
                            'mac' => $mac,
                            'remote' => $remote,
                            'bytes' => strlen($packet),
                            'packet_hex' => bin2hex(substr($packet, 0, 256)),
                            'truncated' => strlen($packet) > 256,
                        ]);
                    } finally {
                        flock($f, LOCK_UN);
                        fclose($f);
                    }
                });
            } catch (\Throwable $e) {
                error_log('UTX discard log failure: ' . $e->getMessage());
            }
        }
        // END TEST-DIAGNOSE. Niemals eine Fehlerantwort an den Absender senden.
        return [];
    }

    static function mkdir(string $p): void
    {
        if (!is_dir($p) && !@mkdir($p, 0700, true) && !is_dir($p)) {
            throw new \RuntimeException('Verzeichnis nicht schreibbar');
        }
    }

    function device(string $mac): string
    {
        Protocol::hex($mac, 8);
        $mac = strtolower($mac);
        return $this->c['data_dir'] . '/var/'
            . substr($mac, 0, 2) . '/' . substr($mac, 2, 2) . '/' . $mac;
    }

    static function read(string $path): ?array
    {
        clearstatcache(true, $path);
        return is_file($path)
            ? json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR) : null;
    }

    // Erst vollständig schreiben und synchronisieren, dann atomar ersetzen.
    // Die aufrufende Gerätesperre schützt die gesamte Lesen-Ändern-Schreiben-Folge.
    static function write(string $path, array $value): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $f = fopen($tmp, 'xb');
        if (!$f) throw new \RuntimeException('Schreibfehler');
        try {
            chmod($tmp, 0600);
            $text = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
            if (fwrite($f, $text) !== strlen($text) || !fflush($f) || !fsync($f)) {
                throw new \RuntimeException('Persistieren fehlgeschlagen');
            }
            fclose($f);
            $f = null;
            // Unter Windows scheitert das Ersetzen, solange ein anderer Prozess die
            // Zieldatei gerade liest ("Zugriff verweigert"); das dauert Millisekunden.
            for ($try = 0; !@rename($tmp, $path); $try++) {
                if ($try >= 50) throw new \RuntimeException('Atomarer Austausch fehlgeschlagen');
                usleep(10000);
            }
        } finally {
            if (is_resource($f)) fclose($f);
            if (is_file($tmp)) unlink($tmp);
        }
    }

    function lock(string $mac, callable $fn): mixed
    {
        return $this->access(fn() => $this->deviceLock($mac, $fn));
    }

    private function deviceLock(string $mac, callable $fn): mixed
    {
        $dir = $this->device($mac);
        // Unbekannte Geräte werden nicht automatisch provisioniert.
        if (!is_file($dir . '/stat/device.json')) return null;
        $f = fopen($dir . '/session/device.lock', 'c+b');
        if (!$f || !flock($f, LOCK_EX)) throw new \RuntimeException('Gerätesperre');
        try {
            return $fn($dir);
        } finally {
            flock($f, LOCK_UN);
            fclose($f);
        }
    }

    function enroll(string $mac, string $psk): void
    {
        $this->access(fn() => $this->enrollDevice($mac, $psk));
    }

    private function enrollDevice(string $mac, string $psk): void
    {
        $mac = strtolower($mac);
        Protocol::hex($mac, 8);
        Protocol::hex($psk, 16);
        $dir = $this->device($mac);
        foreach (['stat', 'session', 'dyn'] as $part) self::mkdir($dir . '/' . $part);
        $f = fopen($dir . '/session/device.lock', 'c+b');
        flock($f, LOCK_EX);
        try {
            if (is_file($dir . '/stat/device.json')) {
                throw new \RuntimeException('Gerät bereits registriert');
            }
            self::write($dir . '/stat/device.json', [
                'mac' => $mac, 'psk' => strtolower($psk), 'created' => gmdate('c'),
                'blocks' => self::blockSizes($this->c['blocks']),
            ]);
            $this->log($dir, ['event' => 'enrolled']);
        } finally {
            flock($f, LOCK_UN);
            fclose($f);
        }
    }

    const BLOCK_KEYS = ['udp_down', 'udp_up', 'tcp_down', 'tcp_up'];
    const BLOCK_MAX = 15000;

    /** Genau die vier Blockgrößen als ganze Zahlen von 1 bis BLOCK_MAX, sonst Fehler. */
    static function blockSizes(mixed $value): array
    {
        $out = [];
        foreach (self::BLOCK_KEYS as $key) {
            $n = is_array($value) ? ($value[$key] ?? null) : null;
            if (!is_int($n) || $n < 1 || $n > self::BLOCK_MAX) {
                throw new \RuntimeException("blocks.$key muss eine ganze Zahl von 1 bis " . self::BLOCK_MAX . ' sein.');
            }
            $out[$key] = $n;
        }
        return $out;
    }

    /**
     * Blockgrößen des Geräts aus stat/device.json (Datenbytes je Dateiblock, Richtung aus
     * Gerätesicht). Fehlende Werte werden mit den Vorgaben ergänzt und gespeichert, damit
     * sie dort sichtbar und änderbar sind. Nur innerhalb der Gerätesperre aufrufen.
     */
    function blocks(string $dir): array
    {
        $path = $dir . '/stat/device.json';
        $device = self::read($path) ?? throw new \RuntimeException('Gerätedatei fehlt.');
        $given = is_array($device['blocks'] ?? null) ? $device['blocks'] : [];
        $blocks = self::blockSizes($given + self::blockSizes($this->c['blocks']));
        if ($blocks !== ($device['blocks'] ?? null)) {
            $device['blocks'] = $blocks;
            self::write($path, $device);
        }
        return $blocks;
    }

    /** Größte Antwort für das Gerät: sein Empfangspuffer ist die Blockgröße plus 10 %. */
    static function replyLimit(array $blocks, string $transport): int
    {
        $n = $blocks[($transport === 'udp' ? 'udp' : 'tcp') . '_down'];
        return $n + intdiv($n, 10);
    }

    // JSONL: ein JSON-Objekt pro Zeile. Tagesdateien in UTC, Größenrotation und Aufbewahrung.
    function log(string $dir, array $event): void
    {
        $root = $dir . '/dyn';
        self::mkdir($root);
        $path = $root . '/' . gmdate('Y-m-d') . '.jsonl';
        clearstatcache(true, $path);
        if (is_file($path) && filesize($path) > $this->c['log_bytes']) {
            if (is_file($path . '.1')) unlink($path . '.1');
            rename($path, $path . '.1');
        }
        $line = json_encode(
            ['utc' => gmdate('c')] + $event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        ) . "\n";
        if (file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new \RuntimeException('Log nicht schreibbar');
        }
        $cutoff = gmdate('Y-m-d', time() - $this->c['log_days'] * 86400);
        foreach (glob($root . '/*.jsonl*') ?: [] as $old) {
            if (substr(basename($old), 0, 10) < $cutoff) unlink($old);
        }
    }

    // Nur für bestehende Links in historischen Admin-Logs.
    static function isPayloadFile(string $name): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}-payload-(?:(?:RX|TX)-)?[a-f0-9]{16}\.txt$/D', $name) === 1;
    }

    // Nur innerhalb der Gerätesperre aufrufen. Ein gemeinsamer Ablauf für Request und GC.
    // true bedeutet: Session unbrauchbar; sie darf nicht mehr verwendet werden.
    function expireSession(string $dir, array $s, string $trigger): bool
    {
        $reason = Protocol::sessionEndReason($s, $this->c);
        if ($reason === null) return false;

        $path = $dir . '/session/current.json';
        if (!is_file($path)) return true;
        if (!unlink($path)) throw new \RuntimeException('Session nicht gelöscht');
        $this->log($dir, [
            'event' => 'expired',
            'session_id' => $s['log_id'] ?? null,
            'session_status' => $s['active'] ? 'ACTIVE' : 'READY',
            'reason' => $reason,
            'trigger' => $trigger,
        ]);
        return true;
    }

    // UDP ruft dies periodisch auf; HTTP-only kann dafür einen geplanten CLI-Aufruf nutzen.
    function expire(): int
    {
        $count = 0;
        foreach (glob($this->c['data_dir'] . '/var/*/*/*/stat/device.json') ?: [] as $file) {
            $mac = basename(dirname($file, 2));
            $count += $this->lock($mac, function ($dir) {
                $path = $dir . '/session/current.json';
                $s = self::read($path);
                if (!$s) return 0;
                return $this->expireSession($dir, $s, 'cleanup') ? 1 : 0;
            }) ?? 0;
        }
        return $count;
    }
}
