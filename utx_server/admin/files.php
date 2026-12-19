<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/sw/web.php';
admin();
$notice = $_SESSION['user_cleanup'] ?? [];
unset($_SESSION['user_cleanup']);
session_write_close();

function unavailable(): never
{
    http_response_code(404);
    page('Messdateien');
    exit('<p>Datei oder Gerät nicht verfügbar. <a href="files.php">Zur Übersicht</a></p></body></html>');
}

$root = dirname(__DIR__) . '/user/data';
if (is_link(dirname($root)) || is_link($root) || !is_readable($root)) unavailable();
$devices = [];
foreach (scandir($root) ?: [] as $id) {
    if (preg_match('/^[a-f0-9]{16}$/D', $id) && !is_link("$root/$id") && is_dir("$root/$id")) {
        $devices[] = $id;
    }
}
$mac = $_GET['mac'] ?? ($devices[0] ?? '');
$day = $_GET['day'] ?? '';
$direction = $_GET['dir'] ?? '';
$selected = $_GET['file'] ?? '';
if (($mac !== '' && !in_array($mac, $devices, true))
    || !is_string($day) || ($day !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day))
    || !in_array($direction, ['', 'RX', 'TX'], true)
    || !is_string($selected) || ($selected !== '' && !Utx\Store::isPayloadFile($selected))) unavailable();

// Only stat files for one UTC day. The random filename suffix is not chronological.
$days = [];
$files = [];
if ($mac !== '') {
    $folder = "$root/$mac";
    if (!is_readable($folder)) unavailable();
    foreach (scandir($folder, SCANDIR_SORT_DESCENDING) ?: [] as $name) {
        if (!Utx\Store::isPayloadFile($name)) continue;
        $date = substr($name, 0, 10);
        $days[$date] = true;
        if ($date !== ($day ?: array_key_first($days))) continue;
        $type = str_contains($name, '-RX-') ? 'RX' : (str_contains($name, '-TX-') ? 'TX' : '–');
        if ($direction !== '' && $type !== $direction) continue;
        $path = "$folder/$name";
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) continue;
        $files[$name] = ['time' => $stat['mtime'], 'type' => $type, 'size' => $stat['size']];
    }
}
uasort($files, static fn($a, $b) => ($b['time'] <=> $a['time']) ?: ($a['type'] <=> $b['type']));
$pages = max(1, (int)ceil(count($files) / 20));
$number = min($pages, max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1));
$rows = array_slice($files, ($number - 1) * 20, 20, true);
$current = $selected ?: array_key_first($rows);
if ($current !== null) {
    if (!isset($files[$current])) unavailable();
    $text = @file_get_contents("$folder/$current", false, null, 0, 1048577);
    if ($text === false) unavailable();
}
$live = ($_GET['live'] ?? '') === '1' && $selected === '' && $number === 1;
if ($live) header('Refresh: 30');
$link = static fn(array $params) => 'files.php?' . esc(http_build_query($params + ['mac' => $mac, 'day' => $day, 'dir' => $direction]));
page('Messdateien');
?>
<style>
.filters,.panes{display:grid;gap:16px;align-items:start}
.filters{grid-template-columns:minmax(185px,1.3fr) 1fr 1fr auto auto;align-items:end}
.filters .danger{background:#a33229}
.filters label,.filters button,.panes section{margin:0}
.panes{grid-template-columns:2fr 3fr}
.panes section,.panes article,.filters label{min-width:0}
.panes article{position:sticky;top:10px}
.panes h2{margin-top:0;overflow-wrap:anywhere}
.panes pre{max-height:70vh;line-height:1.5}
.panes td,.panes th{padding:7px 4px;font-size:.9rem}
.panes tr.active{background:#e2f2ef}
.panes td:last-child,.panes th:last-child{text-align:right}
.panes a{display:block}
.panes code{font-size:.8rem}
.pager{display:flex;justify-content:space-between;margin-top:12px}
@media(max-width:1000px){.filters{grid-template-columns:1fr 1fr;gap:8px}.filters label:first-child{grid-column:span 2}.filters button{padding:10px 4px;align-self:stretch}.panes{grid-template-columns:1fr}.panes article{grid-row:1;position:static}body{padding:0 12px;margin:14px auto}.panes section,form.filters{padding:14px}.filters select{padding:7px 3px}}
</style>
<nav><a href="../index.php">Übersicht</a> · <a href="index.php">Geräte &amp; Logs</a></nav>
<?php if (!$devices): ?>
<p class="notice">Noch keine Geräteordner in user/data/ vorhanden.</p>
<?php else: ?>
<form class="card filters" method="get">
  <label>Gerät<select name="mac">
  <?php foreach ($devices as $id): ?>
    <option <?= $id === $mac ? 'selected' : '' ?>><?= esc($id) ?></option>
  <?php endforeach; ?>
  </select></label>
  <label>Tag (UTC)<select name="day">
    <option value="">Neuester Tag</option>
    <?php foreach (array_keys($days) as $date): ?>
    <option <?= $day === $date ? 'selected' : '' ?>><?= esc($date) ?></option>
    <?php endforeach; ?>
  </select></label>
  <label>Richtung<select name="dir">
    <option value="">RX und TX</option>
    <option value="RX" <?= $direction === 'RX' ? 'selected' : '' ?>>RX · vom Gerät</option>
    <option value="TX" <?= $direction === 'TX' ? 'selected' : '' ?>>TX · zum Gerät</option>
  </select></label>
  <button>Aktualisieren</button>
  <button class="danger" formaction="cleanup.php" name="scope" value="user">User-Daten löschen</button>
</form>
<?php if (isset($notice[$mac])): ?><p class="notice"><?= esc($notice[$mac]) ?></p><?php endif; ?>
<p><?= $days ? esc($day ?: array_key_first($days)) . ' · ' : '' ?><?= count($files) === 1 ? '1 Datei' : count($files) . ' Dateien' ?> ·
  <a href="<?= $link($live ? [] : ['live' => 1]) ?>"><?= $live ? 'Live-Ansicht anhalten (alle 30 s)' : 'Live-Ansicht starten (alle 30 s)' ?></a>
</p>
<?php if (!$rows): ?>
<p class="notice">Für diese Auswahl gibt es keine Messdateien.</p>
<?php else: ?>
<div class="panes">
<section>
  <h2>Dateien <small>· neueste zuerst</small></h2>
  <table><thead><tr><th>UTC</th><th>Typ</th><th>Datei-ID</th><th>Byte</th></tr></thead><tbody>
  <?php foreach ($rows as $name => $info): ?>
    <tr class="<?= $current === $name ? 'active' : '' ?>">
      <td><a href="<?= $link(['file' => $name, 'day' => substr($name, 0, 10), 'page' => $number]) ?>#text" title="<?= esc($name) ?>"><?= gmdate('H:i:s', $info['time']) ?></a></td>
      <td><?= $info['type'] ?></td><td><code><?= esc(substr($name, -12, 8)) ?></code></td><td><?= $info['size'] ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  <nav class="pager">
    <?php if ($number > 1): ?><a href="<?= $link(['page' => $number - 1]) ?>">← Neuer</a><?php endif; ?>
    <span><?= $number ?> / <?= $pages ?></span>
    <?php if ($number < $pages): ?><a href="<?= $link(['page' => $number + 1]) ?>">Älter →</a><?php endif; ?>
  </nav>
</section>
<article id="text"><section>
  <h2><code><?= esc($current) ?></code></h2>
  <pre><?= esc(substr($text, 0, 1048576)) ?></pre>
  <?php if (strlen($text) > 1048576): ?><small>Vorschau auf 1 MiB gekürzt.</small><?php endif; ?>
</section></article>
</div>
<?php endif; endif; ?>
<form method="post"><?= csrf() ?><button class="secondary" name="logout" value="1">Abmelden</button></form>
</body></html>
