<?php
declare(strict_types=1);
namespace Utx;

/** Application wire formats shared by server and device simulator. */
final class LoggerWire
{
    static function ack(mixed $n): string
    {
        if ($n === null) return '';
        if (!is_int($n) || $n < 0 || $n > 3) throw new \RuntimeException('ack muss null oder eine ganze Zahl von 0 bis 3 sein.');
        return 'r' . chr($n);
    }

    static function filename(mixed $name): string
    {
        if (!is_string($name) || !preg_match('/^[\x21-\x7e]{1,21}$/D', $name)
            || strpbrk($name, '/\\:') !== false || in_array($name, ['.', '..'], true)) {
            throw new \RuntimeException('Dateiname: 1 bis 21 ASCII-Zeichen ohne Leerzeichen, Pfad oder Doppelpunkt.');
        }
        return $name;
    }

    static function fileBlock(string $name, int $flags, int $offset, int $length, int $crc, string $data): string
    {
        self::filename($name);
        if ($offset < 0 || $offset + strlen($data) > $length || $length > 0xffffffff) throw new \RuntimeException('Ungültiger Dateibereich.');
        $body = $name . "\0" . chr($flags) . pack('NNN', $offset, $length, $crc) . $data;
        return 'g' . pack('N', strlen($body)) . $body;
    }

    static function statusRequest(int $status, int $runtime): string
    {
        $body = '0' . pack('CNNnn', $status, 12345678, $runtime, 4, 99);
        return 'S' . pack('N', strlen($body)) . $body;
    }

    static function status(string $request): int
    {
        // Never search arbitrary file bytes for a status marker.
        for ($p = 0, $length = strlen($request); $p + 5 <= $length;) {
            $wire = $request[$p];
            if (!in_array($wire, ['S', 'F', 'D'], true)) return 0;
            $n = unpack('N', substr($request, $p + 1, 4))[1];
            if ($n > $length - $p - 5) return 0;
            if ($wire === 'S') {
                $body = substr($request, $p + 5, $n);
                for ($i = 0; $i < $n;) {
                    switch ($body[$i]) {
                        case '0': return $n - $i >= 14 ? ord($body[$i + 1]) : 0;
                        case '1':
                            $end = strpos($body, "\0", $i + 1);
                            if ($end === false) return 0;
                            $i = $end + 1; break;
                        case '2': $i += 12; break;
                        case '3': $i += 5; break;
                        case '4': $i += 11; break;
                        default: return 0;
                    }
                }
            }
            $p += 5 + $n;
        }
        return 0;
    }
}
