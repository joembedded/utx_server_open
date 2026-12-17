<?php
// Auftrag an ein Gerät: servercmd.json im Geräteverzeichnis (Kommando, Datei, Bestätigung).
// Gespeichert wird unter der Gerätesperre; der Server sendet den Auftrag mit seiner
// nächsten Antwort an dieses Gerät (ServerCommand.php).
require_once dirname(__DIR__) . '/sw/web.php';
$c = admin(); $store = new Utx\Store($c);
$mac = strtolower(trim((string)($_POST['mac'] ?? $_GET['mac'] ?? '')));
$message = ''; $error = false; $editor = null;
try {
    Utx\Protocol::hex($mac, 8);
    if (isset($_POST['save'])) {
        // Bei einem Fehler bleibt die Eingabe stehen; die Revision schützt vor veralteten Ständen.
        $editor = ['json' => (string)($_POST['json'] ?? ''), 'revision' => (string)($_POST['revision'] ?? '')];
        Utx\ServerCommand::save($store, $mac, $editor['json'], $editor['revision']);
        $message = 'Auftrag gespeichert. Er geht mit der nächsten Antwort an das Gerät.';
    }
    $editor = Utx\ServerCommand::load($store, $mac);
} catch (JsonException $e) {
    $error = true; $message = 'Kein gültiges JSON: ' . $e->getMessage();
} catch (Throwable $e) {
    $error = true; $message = $e->getMessage();
}
$source = $c['file_dir'] ?? $c['data_dir'] . '/testdata';
$files = [];
foreach (is_dir($source) ? scandir($source) : [] as $name) {
    if ($name[0] !== '.' && is_file($source . '/' . $name) && preg_match('/^[\x21-\x7e]{1,21}$/D', $name) && !preg_match('#[/\\\\:]#', $name)) {
        $files[] = $name . ' (' . filesize($source . '/' . $name) . ' Byte)';
    }
}
page('Auftrag an Gerät');
echo '<p><a href="index.php#device-' . esc($mac) . '">Geräte &amp; Logs</a> · <a href="files.php?mac=' . esc($mac) . '">Messdateien</a> · <a class="button" href="servercmd.php?mac=' . esc($mac) . '">Neu laden</a></p>';
if ($message !== '') echo '<p class="' . ($error ? 'error' : 'notice') . '">' . esc($message) . '</p>';
if ($editor !== null) {
    echo '<form class="card" method="post">' . csrf() . '<h2>' . esc($mac) . ' · servercmd.json</h2>'
        . '<input type="hidden" name="mac" value="' . esc($mac) . '"><input type="hidden" name="revision" value="' . esc($editor['revision']) . '">'
        . '<label>Auftrag als JSON<textarea name="json" rows="14" spellcheck="false">' . esc($editor['json']) . '</textarea></label>'
        . '<button name="save" value="1">Auftrag speichern</button>'
        . '<p><small>Speichern sendet nichts: Das Gerät meldet sich von selbst, der Auftrag ist Teil der Antwort. '
        . 'Hat der Server inzwischen gesendet und heruntergezählt, wird ein veralteter Stand abgewiesen; dann neu laden.</small></p></form>';
}
?>
<section><h2>Felder</h2>
<table>
<tr><th>Feld</th><th>Bedeutung</th></tr>
<tr><td><code>command</code></td><td>Kommandos für das Gerät, mit <code>|</code> getrennt, z. B. <code>sys bat|app dir</code>. Druckbares ASCII, für die Logger-Firmware höchstens 512 Zeichen.</td></tr>
<tr><td><code>remaining</code></td><td>Wie oft der Server das Kommando noch sendet. Für ein einmaliges Kommando 1. Bei 0 ist der Auftrag erledigt (<code>status</code>: <code>done</code>).</td></tr>
<tr><td><code>ack</code></td><td>Optional 0 bis 3: Das Gerät bestätigt die Ausführung sofort mit einem Status-Transfer und wiederholt ihn bei ausbleibender Antwort so oft.</td></tr>
<tr><td><code>file</code></td><td>Optional eine Datei für das Gerät, hat Vorrang vor <code>command</code>: Name oder <code>{"name": …, "crc": true, "ack": 2}</code>. Mit <code>ack</code> läuft die Übertragung zügig Block für Block.</td></tr>
<tr><td><code>transfer</code></td><td>Fortschritt der Datei, vom Server geführt. Zum erneuten Senden das Feld entfernen, zum Abbrechen <code>file</code> und <code>transfer</code> entfernen.</td></tr>
</table>
<p>Beispiele:</p>
<pre>{"command": "sys bat|app dir", "remaining": 1, "ack": 0}
{"file": {"name": "iparam.utp", "crc": true, "ack": 2}}
{"command": "sys update fw.bin", "remaining": 1, "ack": 0, "file": {"name": "fw.bin", "crc": true, "ack": 2}}</pre>
<p>Dateien für Geräte liegen auf dem Server in <code><?= esc($source) ?></code><?= $files ? ': ' . esc(implode(', ', $files)) : ' (noch keine vorhanden)' ?>.</p>
</section>
<form method="post"><?= csrf() ?><button class="secondary" name="logout" value="1">Abmelden</button></form>
</body></html>
