<?php
require_once dirname(__DIR__) . '/sw/web.php';
require_once dirname(__DIR__) . '/sw/UdpService.php';
$c = admin(); $store = new Utx\Store($c); $service = new Utx\UdpService($c); $message = '';
// Laborfunktionen (Test-PSK, Hinweise auf die Tester) nur, wenn die Tester installiert sind.
$lab = is_file(dirname(__DIR__) . '/tester/page.php');
$notice = $_SESSION['server_cleanup'] ?? [];
unset($_SESSION['server_cleanup']);
$mac = trim((string)($_POST['mac'] ?? '')); $psk = trim((string)($_POST['psk'] ?? ''));
try {
    if (isset($_POST['udp_action'])) { $service->action((string)$_POST['udp_action']); $message = 'Listener-Aktion abgeschlossen.'; }
    elseif (isset($_POST['reset']) || isset($_POST['defaults'])) {
        if (isset($_POST['reset'])) {
            if (($_POST['confirm_reset'] ?? '') !== '1') throw new RuntimeException('Löschen bitte bestätigen.');
            $wasRunning = $service->status()['locked'];
            $service->action('stop');
            try { $store->reset(); $message = 'Alle Benutzerdaten und Logs gelöscht.' . ($lab ? ' Test-PSK eingetragen. Bitte MAC ergänzen.' : ''); }
            finally { if ($wasRunning) $service->action('start'); }
        }
        // Feste Laborvorgabe, unabhängig von den Zugangsdaten des Simulators in sw/local.php.
        $mac = '';
        $psk = $lab ? '000102030405060708090A0B0C0D0E0F' : '';
    } elseif (isset($_POST['enroll'])) { $store->enroll($mac, $psk); $message = 'Gerät registriert.'; }
    $store->expire();
} catch (Throwable $e) { $message = $e->getMessage(); }
$status = $service->status();
page('Geräte & Logs'); echo '<p><a href="../index.php">Übersicht</a> · <a href="files.php">Messdateien</a> · <a class="button" href="index.php">Aktualisieren</a></p><p>' . esc($message) . '</p>';
echo '<section><h2>UDP-Listener</h2><p><span class="badge">' . ($status['running'] ? 'LÄUFT' : ($status['locked'] ? 'STARTET / KEIN LEBENSZEICHEN' : ($status['occupied'] ? 'PORT BELEGT / NICHT STEUERBAR' : 'ANGEHALTEN'))) . '</span> · ' . esc($c['udp_bind'] . ':' . $c['udp_port']) . '</p>';
if ($status['running']) echo '<p>PID ' . (int)$status['pid'] . ' · gestartet ' . esc($status['started']) . '</p>';
echo '<form method="post">' . csrf() . '<button name="udp_action" value="stop">Anhalten</button><button name="udp_action" value="start">Starten</button><button name="udp_action" value="restart">Neustarten</button></form><p><a href="index.php">Status aktualisieren</a></p><small>Vor PHP-Updates anhalten, danach starten. Persistente Sessions und Counter bleiben beim Neustart erhalten. Der Status wird beim Laden dieser Seite geprüft.</small></section>';
echo '<style>.button.danger{background:#a33229}</style>';
echo '<section id="rejected"><h2>Verworfene Pakete</h2><a class="button" href="index.php#rejected">Aktualisieren</a>'
    . '<a class="button danger" href="cleanup.php?scope=rejected">Paketlogs löschen</a>';
if (isset($notice['rejected'])) echo '<p class="notice">' . esc($notice['rejected']) . '</p>';
echo '<p>Diagnose-Logging: ' . ($c['log_discarded'] ? 'aktiv' : 'deaktiviert') . '</p>';
foreach (array_reverse(glob($c['data_dir'] . '/rejected/dyn/*.jsonl*') ?: []) as $log) echo '<p><a href="log.php?scope=rejected&amp;file=' . esc(basename($log)) . '" target="_blank" rel="noopener">' . esc(basename($log)) . ' ↗</a></p>';
echo '</section>';
foreach (glob($c['data_dir'] . '/var/*/*/*/stat/device.json') ?: [] as $file) {
    $d = Utx\Store::read($file); $dir = dirname($file, 2); $s = Utx\Store::read($dir . '/session/current.json');
    echo '<section id="device-' . esc($d['mac']) . '"><h2>' . esc($d['mac']) . '</h2><a class="button" href="index.php#device-' . esc($d['mac']) . '">Aktualisieren</a>';
    echo '<a class="button danger" href="cleanup.php?scope=device&amp;mac=' . esc($d['mac']) . '">Interne Daten löschen</a>';
    if (isset($notice[$d['mac']])) echo '<p class="notice">' . esc($notice[$d['mac']]) . '</p>';
    if ($s) { $valid = true; try { Utx\Protocol::check($s, $c); } catch (Throwable $e) { $valid = false; }
        echo '<p>' . ($valid ? ($s['active'] ? 'Aktiv' : 'READY') : 'Abgelaufen') . ' · ' . esc($s['transport']) . ' · TX ' . $s['tx'] . ' · RX ' . $s['rx'] . '</p>';
    } else echo '<p>Keine Session</p>';
    echo '<details><summary>Gerätedaten und Session (vertraulich)</summary><pre>' . esc(json_encode(['device' => $d, 'session' => $s], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '</pre></details>';
    echo '<p><a href="servercmd.php?mac=' . esc($d['mac']) . '">Auftrag an das Gerät (Kommando, Datei) →</a></p>';
    foreach (array_reverse(glob($dir . '/dyn/*.jsonl*') ?: []) as $log) echo '<p><a href="log.php?mac=' . esc($d['mac']) . '&amp;file=' . esc(basename($log)) . '" target="_blank" rel="noopener">' . esc(basename($log)) . ' ↗</a></p>';
    echo '</section>';
}
echo '<form class="card" method="post">' . csrf() . '<h2>Gerät provisionieren</h2><label>MAC<input name="mac" value="' . esc($mac) . '" pattern="[0-9a-fA-F]{16}" required autocomplete="off"></label><label>PSK<input name="psk" value="' . esc($psk) . '" pattern="[0-9a-fA-F]{32}" required autocomplete="off"></label><button name="enroll" value="1">Anlegen</button>'
    . ($lab ? '<button class="secondary" name="defaults" value="1" formnovalidate>Default-Testwerte einsetzen</button><p><small>Der Button setzt den festen Test-PSK und leert die MAC. Anschließend die MAC des Testgeräts eintragen und Anlegen drücken.</small></p>'
        : '<p><small>MAC: 16 Hexziffern (Geräte-ID). PSK: 32 Hexziffern, der geheime Schlüssel dieses Geräts.</small></p>') . '</form>';
echo '<form class="card" method="post">' . csrf() . '<h2>' . ($lab ? 'Testumgebung zurücksetzen' : 'Alle Geräte und Logs löschen') . '</h2><p>Löscht alle provisionierten Geräte mit PSKs, Sessions und Paketlogs auf dem UTX-Server. Die Daten des User-Webhooks bleiben erhalten. ' . ($lab ? 'Gespeicherte Testerzustände werden ungültig. ' : '') . 'Admin-Zugang und Serverkonfiguration bleiben erhalten.</p><label><input type="checkbox" name="confirm_reset" value="1" required> Alle Benutzerdaten und Logs endgültig löschen</label><button name="reset" value="1">Alle Benutzerdaten und Logs löschen</button></form><form method="post">' . csrf() . '<button name="logout" value="1">Abmelden</button></form></body></html>';
