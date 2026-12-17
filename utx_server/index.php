<?php
require_once __DIR__ . '/sw/web.php'; page(is_file(__DIR__ . '/tester/page.php') ? 'Protokoll-Labor' : 'UTX-Server');
?>
<p>UTX 1.0.0 · X25519 · HKDF-SHA256 · AES-128-GCM</p>
<?php if (is_file(__DIR__ . '/tester/page.php')): ?>
<div class="grid"><section><h2>UDP testen</h2><p>Datagramme, verschlüsselte Testantworten und Fragmentfolgen mit eigenen Countern.</p><a class="button" href="tester/udp_test.php" target="utx_udp">UDP-Fenster öffnen ↗</a></section><section><h2>HTTP/TCP testen</h2><p>Sessionaufbau und binärer Datentransfer über Apache/PHP. Kein zusätzlicher Serverprozess.</p><a class="button" href="tester/tcp_test.php" target="utx_tcp">TCP-Fenster öffnen ↗</a></section></div>
<?php endif; ?>
<section><h2>Geräteverwaltung</h2><p>Gerätespezifische Schlüssel und Sessionzustände, JSONL-Paketlogs und explizite Provisionierung.</p><a href="admin/index.php">Geräte & Logs öffnen →</a></section>
<section><h2>Messdateien</h2><p>Empfangene Messwerte (RX) und Antworten des Servers (TX) nach Gerät und Tag ansehen.</p><a class="button" href="admin/files.php">Dateibrowser öffnen →</a></section>
<?php if (is_file(__DIR__ . '/tester/page.php')): ?>
<p class="muted">Die Testfenster senden vom Rechner dieser PHP-Installation zum eingetragenen Zielserver. Ein Browser selbst besitzt keinen UDP-Socket.</p>
<?php endif; ?>
</body></html>
