<?php

declare(strict_types=1);

namespace Utx;

/** Steuert nur den eigenen Listener kooperativ; beendet niemals fremde Prozesse über deren PID. */
final class UdpService
{
    function __construct(private array $c)
    {
        Store::mkdir($c['data_dir']);
    }

    function status(): array
    {
        // Sperre zeigt Prozessbesitz, Heartbeat dessen Lebenszeichen; PID allein reicht nicht.
        $f = fopen($this->c['data_dir'] . '/udp-listener.lock', 'c+b');
        if (!$f) throw new \RuntimeException('Listener-Sperre nicht lesbar');
        $free = flock($f, LOCK_EX | LOCK_NB);
        $state = Store::read($this->c['data_dir'] . '/udp-status.json') ?? [];
        if ($free) flock($f, LOCK_UN);
        fclose($f);
        $running = !$free && ($state['heartbeat'] ?? 0) >= time() - 5;
        $occupied = false;
        if ($free) {
            $probe = @stream_socket_server(
                'udp://' . $this->c['udp_bind'] . ':' . $this->c['udp_port'],
                $errno, $error, STREAM_SERVER_BIND
            );
            $occupied = !$probe;
            if ($probe) fclose($probe);
        }
        return $state + ['running' => $running, 'locked' => !$free, 'occupied' => $occupied];
    }

    function action(string $action): void
    {
        if (!in_array($action, ['start', 'stop', 'restart'], true)) {
            throw new \RuntimeException('Unbekannte Listener-Aktion');
        }
        // Start/Stop-Aktionen verschiedener Verwaltungsanfragen dürfen sich nicht überholen.
        $f = fopen($this->c['data_dir'] . '/udp-control.lock', 'c+b');
        if (!$f || !flock($f, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Listener wird gerade gesteuert. Bitte erneut versuchen.');
        }
        try {
            if ($action !== 'start') $this->stop();
            if ($action !== 'stop') $this->start();
        } finally {
            flock($f, LOCK_UN);
            fclose($f);
        }
    }

    private function stop(): void
    {
        $s = $this->status();
        if ($s['occupied']) {
            throw new \RuntimeException(
                'UDP-Port belegt. Alten Listener einmal manuell beenden; danach hier starten.'
            );
        }
        if (!$s['locked']) return;
        if (empty($s['instance'])) throw new \RuntimeException('Listener noch nicht bereit.');
        // Nur die aktuelle Instanz darf den Stop-Befehl ausführen; Sessions bleiben erhalten.
        Store::write($this->c['data_dir'] . '/udp-command.json', [
            'instance' => $s['instance'], 'action' => 'stop'
        ]);
        for ($i = 0; $i < 80; $i++) {
            usleep(100000);
            if (!$this->status()['locked']) return;
        }
        throw new \RuntimeException('Listener bestätigt das Anhalten nicht. Status prüfen.');
    }

    private function start(): void
    {
        $s = $this->status();
        if ($s['running']) return;
        if ($s['locked']) {
            throw new \RuntimeException('Listener antwortet nicht oder startet noch.');
        }
        // Ein belegter Port kann einem alten oder fremden Listener gehören.
        $probe = @stream_socket_server(
            'udp://' . $this->c['udp_bind'] . ':' . $this->c['udp_port'],
            $errno, $error, STREAM_SERVER_BIND
        );
        if (!$probe) {
            throw new \RuntimeException(
                'UDP-Port belegt. Alten Listener einmal manuell beenden; danach hier starten.'
            );
        }
        fclose($probe);
        $php = $this->c['php_cli'];
        $script = __DIR__ . '/udp_server.php';
        if (!is_file($php)) {
            throw new \RuntimeException('PHP-CLI nicht gefunden; php_cli in sw/local.php setzen.');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $quote = fn($v) => "'" . str_replace("'", "''", $v) . "'";
            $ps = '$ErrorActionPreference = \'Stop\'; '
                . 'Start-Process -WindowStyle Hidden -FilePath ' . $quote($php)
                . ' -ArgumentList ' . $quote('"' . $script . '"');
            $command = [
                'powershell.exe', '-NoProfile', '-NonInteractive', '-EncodedCommand',
                base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8'))
            ];
            $null = 'NUL';
        } else {
            $command = [
                '/bin/sh', '-c', 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script)
                    . ' </dev/null >/dev/null 2>&1 &'
            ];
            $null = '/dev/null';
        }
        $process = proc_open($command, [
            0 => ['file', $null, 'r'], 1 => ['file', $null, 'a'], 2 => ['file', $null, 'a']
        ], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new \RuntimeException('Listener konnte nicht gestartet werden.');
        }
        for ($i = 0; $i < 80; $i++) {
            usleep(100000);
            if ($this->status()['running']) return;
        }
        throw new \RuntimeException('Kein Start bestätigt. PHP-CLI und UDP-Port prüfen.');
    }
}
