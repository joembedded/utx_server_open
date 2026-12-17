<?php

declare(strict_types=1);

// Lokale Wartung: Provisionierung und Aufräumen nutzen denselben Store wie die Server.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/bootstrap.php';
$c = utx_config();
$store = new Utx\Store($c);
try {
    switch ($argv[1] ?? '') {
        case 'gc':
            echo $store->expire() . " abgelaufene Sessions entfernt\n";
            break;
        case 'enroll-test':
            $store->enroll($c['test_mac'], $c['test_psk']);
            echo "Testgerät angelegt\n";
            break;
        case 'enroll':
            // PSK über stdin lesen, damit er nicht als Kommandozeilenargument sichtbar wird.
            $store->enroll($argv[2] ?? '', trim(stream_get_contents(STDIN)));
            echo "Gerät angelegt\n";
            break;
        case 'password':
            $password = trim(stream_get_contents(STDIN));
            if (strlen($password) < 12) {
                throw new RuntimeException(
                    'Passwort mit mindestens 12 Zeichen über stdin übergeben.'
                );
            }
            $path = __DIR__ . '/local.php';
            $local = is_file($path) ? require $path : [];
            $local['admin_password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            file_put_contents($path, "<?php\nreturn " . var_export($local, true) . ";\n", LOCK_EX);
            chmod($path, 0600);
            echo "Passwort gesetzt\n";
            break;
        default:
            echo "php sw/manage.php enroll-test\n"
                . "php sw/manage.php enroll MAC < psk.txt\n"
                . "php sw/manage.php password < password.txt\n"
                . "php sw/manage.php gc\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
