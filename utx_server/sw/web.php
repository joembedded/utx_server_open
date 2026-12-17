<?php

declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
function esc(mixed $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function packet_summary(array $entry): string
{
    $label = (string)($entry['event'] ?? '');
    if (isset($entry['transport'])) $label .= ' · ' . strtoupper($entry['transport']);
    $type = $entry['type'] ?? '';
    if ($type !== '') $label .= ' · ' . (in_array($type, ['SRequest', 'Data2Server'], true) ? 'Gerät → Server' : 'Server → Gerät');
    if (isset($entry['wire_byte_hex'])) $label .= ' · ' . (($entry['frag'] ?? 0) > 1 ? 'Fragmentstart ' : 'Wire ') . ($entry['wire_byte'] !== null ? '“' . $entry['wire_byte'] . '” ' : '') . '0x' . strtoupper($entry['wire_byte_hex']);
    if (isset($entry['payload_bytes'])) $label .= ' · Payload ' . $entry['payload_bytes'] . ' B';
    if (!empty($entry['public_key_bytes'])) $label .= ' · Public Key ' . $entry['public_key_bytes'] . ' B';
    if (!empty($entry['frag'])) $label .= ' · Fragment ' . $entry['frag'];
    return $label;
}
function page(string $title, bool $scripts = false): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" . ($scripts ? "; script-src 'self'; connect-src 'self'" : ''));
    header('X-Content-Type-Options: nosniff');
    echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>UTX · ' . esc($title) . '</title><style>'
        . ':root{color-scheme:light}*{box-sizing:border-box}body{font:16px/1.55 system-ui,sans-serif;color:#183040;background:#f0f4f5;max-width:1120px;margin:36px auto;padding:0 24px}h1{font-size:2rem;margin:0}h2{font-size:1.15rem}a{color:#086b70}header{border-bottom:3px solid #16878c;padding-bottom:18px;margin-bottom:24px}.eyebrow{letter-spacing:.15em;font-size:.75rem;color:#526970}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:20px}section,form.card,details.card{background:white;border:1px solid #d7e1e4;border-radius:12px;padding:22px;margin:18px 0}label{display:block;margin:12px 0}input,textarea,select,button{font:inherit;padding:9px;border:1px solid #a5bbc1;border-radius:6px}input:not([type=checkbox]),textarea,select{width:100%}button,.button{display:inline-block;background:#087b80;color:white;border:0;border-radius:6px;padding:10px 18px;text-decoration:none;cursor:pointer;margin:6px 6px 6px 0}button.secondary{background:#516971}pre,code{font-family:ui-monospace,Consolas,monospace}pre{white-space:pre-wrap;overflow-wrap:anywhere;max-height:360px;overflow:auto;font-size:.83rem}.muted,small{color:#526970}.notice{padding:14px;background:#e2f2ef;border-left:4px solid #16878c}.error{padding:14px;background:#fff0e9;border-left:4px solid #b45127}table{width:100%;border-collapse:collapse}th,td{text-align:left;border-bottom:1px solid #d7e1e4;padding:8px}summary{cursor:pointer}.badge{font-size:.8rem;background:#d8eeeb;padding:4px 8px;border-radius:4px}</style>'
        . '<body><header><div class="eyebrow">JOEMBEDDED · UTX-Server ' . esc(utx_config()['version']) . '</div><h1>' . esc($title) . '</h1></header>';
}
function csrf(): string
{
    return '<input type="hidden" name="csrf" value="' . esc($_SESSION['csrf']) . '">';
}
function admin(): array
{
    // Der Release-Build entfernt tester/ vollständig. Im Labor gilt dies auch für Admin/Logs.
    $tester = is_file(dirname(__DIR__) . '/tester/password.php');
    if ($tester) require_once dirname(__DIR__) . '/tester/password.php';
    $c = utx_config();
    Utx\Store::mkdir($c['data_dir'] . '/admin-sessions');
    ini_set('session.use_strict_mode', '1');
    session_save_path($c['data_dir'] . '/admin-sessions');
    session_name('UTXV1ADMIN');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Formular abgelaufen');
    }
    $message = '';
    if (isset($_POST['login'])) {
        // Global rate file serializes workers and prevents cookie-reset bypass.
        $lock = fopen($c['data_dir'] . '/login.lock', 'c+b');
        flock($lock, LOCK_EX);
        try {
            $path = $c['data_dir'] . '/login-rate.json';
            $r = Utx\Store::read($path) ?? ['time' => time(), 'count' => 0];
            if (time() - $r['time'] >= 60) $r = ['time' => time(), 'count' => 0];
            $r['count']++;
            Utx\Store::write($path, $r);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if ($r['count'] <= 10 && $c['admin_password_hash'] !== '' && password_verify((string)($_POST['password'] ?? ''), $c['admin_password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['auth'] = hash('sha256', $c['admin_password_hash']);
            $_SESSION['until'] = time() + 28800;
            if ($tester) tester_password(true);
        } else $message = 'Anmeldung fehlgeschlagen oder zu viele Versuche.';
    }
    if (isset($_POST['logout'])) {
        $_SESSION = [];
        session_destroy();
        header('Location: ../');
        exit;
    }
    if (($_SESSION['until'] ?? 0) < time() || !hash_equals(hash('sha256', $c['admin_password_hash']), $_SESSION['auth'] ?? '')) {
        page('Anmeldung');
        if ($c['admin_password_hash'] === '') echo '<p>Zuerst <code>php sw/manage.php password</code> ausführen.</p>';
        else echo '<p>' . esc($message) . '</p><form class="card" method="post">' . csrf() . '<label>Admin-Passwort<input type="' . ($tester ? 'text' : 'password') . '" name="password" value="' . esc($tester ? tester_password() : '') . '" autocomplete="current-password" required></label><button name="login" value="1">Anmelden</button></form>';
        exit;
    }
    $resetVersion = Utx\Store::read($c['data_dir'] . '/reset-version.json')['id'] ?? '';
    if (($_SESSION['reset_version'] ?? '') !== $resetVersion) {
        foreach (array_keys($_SESSION) as $key) if (str_starts_with($key, 'client_')) unset($_SESSION[$key]);
        $_SESSION['reset_version'] = $resetVersion;
    }
    return $c;
}
