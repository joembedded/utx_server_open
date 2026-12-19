<?php
require_once __DIR__ . '/sw/web.php'; page('UTX-Server');
?>
<p>UTX 1.0.0 · X25519 · HKDF-SHA256 · AES-128-GCM</p>
<section><h2>Geräteverwaltung</h2><p>Gerätespezifische Schlüssel und Sessionzustände, JSONL-Paketlogs und explizite Provisionierung.</p><a href="admin/index.php">Geräte & Logs öffnen →</a></section>
<section><h2>Messdateien</h2><p>Empfangene Messwerte (RX) und Antworten des Servers (TX) nach Gerät und Tag ansehen.</p><a class="button" href="admin/files.php">Dateibrowser öffnen →</a></section>
</body></html>
