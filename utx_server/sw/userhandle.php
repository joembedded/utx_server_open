<?php

declare(strict_types=1);

namespace Utx;

const TESTMODE_ACTIVE = false;

/**
 * Testkommandos bleiben lokal. Für andere Anfragen liefert der Hook ggf. einen
 * fertigen z-Block. Ein laufender Serverauftrag (g/z mit optionalem r) hat Vorrang.
 * Nur null aus diesem Dispatcher bedeutet für das Protokoll "keine Antwort".
 */
function userhandle(
    string $request,
    ?callable $timestampSuffix = null,
    ?callable $hook = null,
    ?bool $testmode = null
): ?string {
    $wireByte = $request[0] ?? '';

    // Testkommandos nur bei aktiviertem Testmodus auswerten.
    if ($testmode ?? TESTMODE_ACTIVE) {
        switch ($wireByte) {
            case '@':
                return null;
            case 'A':
                return 'a';
            case 'B':
                return 'b' . substr($request, 1);
            case 'C':
                // Dummy-Daten vergrößern nur die Anfrage. Maximal sechs Längenziffern.
                if (!preg_match('/^C([0-9]{1,6})(?:\s.*)?$/sD', $request, $m)) return null;
                $n = (int)$m[1];
                // Ein vollständiger Block mit genau einem 'c'; der Server fragmentiert ihn.
                return 'c' . substr(str_repeat('ABCDEFGHIJKLMNOPQRSTUVWXYZ', (int)ceil($n / 26)), 0, $n);

            case 'X':
                // Lehrbeispiel : ASCII-/Binärbytes umkehren; 'XHalloWelt' ergibt 'xtleWollaH'.
                // strrev arbeitet byteweise, nicht mit UTF-8-Zeichen oder Graphemen.
                // Und ein evtl. vorhandenes Serverkommando unverändert anhängen.
                $reply = 'x' . strrev(substr($request, 1));
                return $reply . ($timestampSuffix ? $timestampSuffix(strlen($reply)) : '');
        }
    }

    // Keine Antwortschleifen. Ohne angeschlossenen Hook nur die bekannten Logger-Anfragen.
    if ($wireByte === '' || str_contains('abcxtzrg', $wireByte)) return null;
    if ($hook === null && !str_contains('FDSG', $wireByte)) return null;
    $userReply = $hook ? $hook($request) : null;
    $pending = $timestampSuffix ? $timestampSuffix(0) : '';
    return $pending !== '' ? $pending : ($userReply ?? 't' . pack('N', time()));
}
