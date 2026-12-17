<?php
require_once dirname(__DIR__) . '/sw/web.php'; $c = admin(); $store = new Utx\Store($c);
try {
    $mac = (string)($_GET['mac'] ?? ''); $name = (string)($_GET['file'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}\.jsonl(?:\.1)?$/D', $name)) throw new RuntimeException();
    $rejected = ($_GET['scope'] ?? '') === 'rejected';
    $path = ($rejected ? $c['data_dir'] . '/rejected' : $store->device($mac)) . '/dyn/' . $name;
    $query = $rejected ? 'scope=rejected' : 'mac=' . esc($mac);
    if (!is_file($path)) throw new RuntimeException();
    $offset = max(0, min(10000000, (int)($_GET['offset'] ?? 0)));
    page('JSONL · ' . ($rejected ? 'Verworfene Pakete' : $mac)); echo '<p><a href="index.php">Geräte & Logs</a> · <a class="button" href="?' . $query . '&amp;file=' . esc($name) . '&amp;offset=' . $offset . '">Aktualisieren</a></p>';
    if (!$rejected) echo '<p class="muted">SRequest / Data2Server: Gerät → Server. SReply / Server2Data: Server → Gerät. Der Server antwortet nur auf eingehende Pakete. SRequest/SReply bereiten die Session vor; das erste gültige Data2Server-Paket aktiviert sie innerhalb von ' . (int)$c['pending_seconds'] . ' Sekunden. Bei @ entfällt die Antwort. Payload-Länge = Klartextbytes inklusive Wire-Byte, ohne Header, MAC und Tag. Bei Folgefragmenten bezeichnet „Fragmentstart“ deren erstes Klartextbyte. Ältere rx/tx-Einträge verwenden die Serversicht.</p>';
    $f = new SplFileObject($path); $f->seek($offset);
    for ($i = 0; $i < 100 && !$f->eof(); $i++, $f->next()) {
        $line = trim($f->current()); if (!$line) continue;
        $entry = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        echo '<details class="card"><summary>' . esc(($entry['utc'] ?? '') . ' · ' . packet_summary($entry)) . '</summary>';
        if (!$rejected && is_string($entry['payload_text_file'] ?? null) && Utx\Store::isPayloadFile($entry['payload_text_file'])) {
            echo '<p><a href="payload.php?mac=' . esc($mac) . '&amp;file=' . esc($entry['payload_text_file']) . '">Payload im Klartext (vollständiger Block)</a></p>';
        }
        echo '<pre>' . esc(json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</pre></details>';
    }
    if (!$f->eof()) echo '<a href="?' . $query . '&amp;file=' . esc($name) . '&amp;offset=' . ($offset + 100) . '">Nächste 100 Einträge →</a>';
    echo '</body></html>';
} catch (Throwable $e) { http_response_code(404); echo 'Log nicht verfügbar'; }
