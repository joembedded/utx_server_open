<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/sw/web.php';
$store = new Utx\Store(admin());

// Nur bekannte Dateien direkt im jeweiligen Ordner entfernen. Nie Links folgen.
function clearFiles(string $dir, callable $matches): int
{
    if (is_link($dir) || !is_dir($dir)) throw new RuntimeException('Ungültiger Datenordner');
    $count = 0;
    foreach (new FilesystemIterator($dir) as $entry) {
        if (!$matches($entry->getFilename())) continue;
        if ($entry->isLink() || !$entry->isFile() || !@unlink($entry->getPathname())) {
            throw new RuntimeException('Datei konnte nicht gelöscht werden');
        }
        $count++;
    }
    return $count;
}

function clearData(Utx\Store $store, string $scope, string $mac): int
{
    $root = $store->c['data_dir'];
    $log = static fn(string $name) => preg_match('/^\d{4}-\d{2}-\d{2}\.jsonl(?:\.1)?$/D', $name);
    if ($scope === 'rejected') {
        // Auch Verwerfungen unbekannter Absender laufen unter Store::access().
        return $store->access(static function () use ($root, $log) {
            $dir = $root . '/rejected';
            if (is_link($dir) || is_link("$dir/dyn")) throw new RuntimeException('Ungültiger Logordner');
            return is_dir("$dir/dyn") ? clearFiles("$dir/dyn", $log) : 0;
        }, true);
    }

    $dir = $store->device($mac);
    foreach ([dirname($dir, 3), dirname($dir, 2), dirname($dir), $dir,
              "$dir/stat", "$dir/session", "$dir/session/device.lock"] as $path) {
        if (is_link($path)) throw new RuntimeException('Ungültiger Gerätepfad');
    }
    if ($scope === 'user') {
        $clear = static function () use ($mac) {
            $user = dirname(__DIR__) . '/user';
            if (is_link($user) || is_link("$user/data")) throw new RuntimeException('Ungültiger User-Pfad');
            return clearFiles("$user/data/$mac", static fn($name) =>
                Utx\Store::isPayloadFile($name) || $name === 'utd-state.json');
        };
        // Der Server hält die Gerätesperre auch während des Webhook-Aufrufs.
        // Nach einem Server-Reset können Messdateien ohne Provisionierung übrig sein.
        return $store->lock($mac, $clear) ?? $store->access($clear, true);
    }
    return $store->lock($mac, static function ($dir) use ($log) {
        $count = clearFiles("$dir/dyn", static fn($name) => $log($name) || Utx\Store::isPayloadFile($name));
        $count += clearFiles($dir, static fn($name) => preg_match('/^servercmd\.json(?:\.[a-f0-9]{12}\.tmp)?$/D', $name));
        return $count + clearFiles("$dir/session", static fn($name) => preg_match('/^current\.json(?:\.[a-f0-9]{12}\.tmp)?$/D', $name));
    }) ?? throw new RuntimeException('Gerät nicht provisioniert');
}

$scope = $_GET['scope'] ?? '';
$mac = $_GET['mac'] ?? '';
if (!in_array($scope, ['device', 'user', 'rejected'], true) || !is_string($mac)
    || ($scope === 'rejected' ? $mac !== '' : !preg_match('/^[a-f0-9]{16}$/D', $mac))) {
    http_response_code(400);
    exit('Ungültige Auswahl.');
}
[$title, $detail, $back] = match ($scope) {
    'device' => ["Interne Daten von $mac löschen?",
        'Alle Paketlogs, die aktuelle Session und der Geräteauftrag einschließlich laufender Übertragungen werden gelöscht. '
        . 'Das Gerät muss eine neue Session starten. Provisionierung, PSK, Blockgrößen und User-Daten bleiben erhalten.',
        "index.php#device-$mac"],
    'rejected' => ['Logs verworfener Pakete löschen?',
        'Die Diagnoseprotokolle verworfener Pakete aller Absender werden für alle Tage gelöscht. Die Gerätedaten bleiben erhalten.',
        'index.php#rejected'],
    'user' => ["User-Daten von $mac löschen?",
        'Alle Messdateien dieses Geräts für alle Tage und beide Richtungen (RX und TX) sowie der UTD-Zwischenstand werden gelöscht. '
        . 'Die Anzeigefilter gelten hier nicht. Interne Serverdaten und Provisionierung bleiben erhalten.',
        "files.php?mac=$mac"],
};

// Einmalige, an die Auswahl gebundene Bestätigung zusätzlich zum CSRF-Schutz von admin().
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['login'])) {
    $pending = $_SESSION['cleanup'] ?? null;
    if (!$pending || $pending['scope'] !== $scope || $pending['mac'] !== $mac
        || $pending['until'] < time() || $pending['token'] !== ($_POST['confirm'] ?? null)) {
        http_response_code(409);
        page('Bestätigung ungültig oder abgelaufen');
        exit('<p><a href="' . esc($back) . '">Zurück zur Auswahl</a></p></body></html>');
    }
    unset($_SESSION['cleanup']);
    try {
        $count = clearData($store, $scope, $mac);
    } catch (Throwable $e) {
        error_log('UTX cleanup: ' . $e->getMessage());
        http_response_code(500);
        page('Löschen nicht vollständig möglich');
        exit('<p class="error">Bitte Datenordner und Schreibrechte prüfen. Einzelne Dateien können bereits gelöscht sein.</p>'
            . '<a href="' . esc($back) . '">Zurück</a></body></html>');
    }
    $key = $scope === 'user' ? 'user_cleanup' : 'server_cleanup';
    $_SESSION[$key] = [($mac ?: 'rejected') => match ($count) {
        0 => 'Keine Dateien zum Löschen vorhanden.',
        1 => '1 Datei gelöscht.',
        default => "$count Dateien gelöscht.",
    }];
    header("Location: $back", true, 303);
    exit;
}

$token = bin2hex(random_bytes(16));
$_SESSION['cleanup'] = compact('scope', 'mac', 'token') + ['until' => time() + 300];
page($title);
?>
<style>h1{overflow-wrap:anywhere}button.danger{background:#a33229}</style>
<form class="card" method="post">
  <?= csrf() ?>
  <p><?= esc($detail) ?></p>
  <p><strong>Das Löschen kann nicht rückgängig gemacht werden.</strong></p>
  <a class="button" href="<?= esc($back) ?>">Abbrechen</a>
  <button class="danger" name="confirm" value="<?= esc($token) ?>">Endgültig löschen</button>
</form>
</body></html>
