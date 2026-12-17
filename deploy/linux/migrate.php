<?php
// Used only by install.sh. Transfer provisioned IDs/PSKs and admin hash, never sessions.
$stage = getenv('UTX_STAGE'); $old = getenv('UTX_OLD');
if (!$stage || !$old || !is_dir($stage) || !str_starts_with($stage, '/var/www/html/.utx-v1-')) throw new RuntimeException('Invalid stage');
require $stage . '/sw/bootstrap.php';
$oldConfig = [];
foreach ([$old . '/sw/local.php', $old . '/sw/conf/local.conf.php'] as $f) if (is_file($f)) { $oldConfig = require $f; break; }
if (empty($oldConfig['admin_password_hash'])) {
    // Fresh installation: create credentials on the destination, never upload a local password/hash.
    $password = bin2hex(random_bytes(18));
    $passwordFile = dirname($old) . '/admin-password.txt';
    file_put_contents($passwordFile, $password . "\n"); chmod($passwordFile, 0600);
    $oldConfig['admin_password_hash'] = password_hash($password, PASSWORD_DEFAULT);
    sodium_memzero($password);
    echo 'New admin password stored for root at ' . $passwordFile . "\n";
}
$local = ['admin_password_hash' => $oldConfig['admin_password_hash'] ?? ''];
$local['user_hook_url'] = $oldConfig['user_hook_url'] ?? 'http://127.0.0.1/iot/user/sw/user_hook.php';
$local['user_hook_token'] = $oldConfig['user_hook_token'] ?? '';
$local['testmode_active'] = $oldConfig['testmode_active'] ?? false;
file_put_contents($stage . '/sw/local.php', "<?php\nreturn " . var_export($local, true) . ";\n");
$c = utx_config(); $store = new Utx\Store($c);
foreach (glob($old . '/data/var/*/*/*/stat/device.json') ?: [] as $file) {
    $d = Utx\Store::read($file); $store->enroll($d['mac'], $d['psk']);
}
