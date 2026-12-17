<?php
declare(strict_types=1);
namespace Utx;

/**
 * Binärsätze der Logdatei data.utd lesen: Messwerte als float16/float32 und
 * Transferergebnisse, gemischt mit Textzeilen.
 * Format: docs/UTX_JesFS_Zephyr_Referenz_Binaere_Messdaten.md.
 *
 * decode() nimmt einen beliebigen Ausschnitt der Datei. Ein am Ende noch
 * offener Satz kommt als Rest zurück und gehört vor den nächsten Ausschnitt.
 */
final class UtdDecode
{
    const ESC = 0xFE;
    const BREAK = 0x03;
    const TRANSFER_OK = 0x07;
    const TRANSFER_ERR = 0x08;
    const HK2 = 0x10;
    /** Startcode => [mit Zeit, Alarm] */
    const VALUES = [0x02 => [true, false], 0x04 => [true, true], 0x05 => [false, false], 0x06 => [false, true]];
    const CHANNELS_MAX = 90;
    const HK_FIRST = 90;
    const ERR_BASE = 2000;

    private const INCOMPLETE = 1;
    private const INTERRUPTED = 2;
    private const INVALID = 3;

    /**
     * $synced: der Ausschnitt beginnt an einem Satz- oder Textanfang
     * (Dateianfang oder Fortsetzung mit vorangestelltem Rest). Sonst ist bis
     * zum ersten Code unbekannt, was die Bytes sind.
     * $final: es folgt nichts mehr; ein offener Satz ist unvollständig.
     *
     * Rückgabe [Einträge, Rest, synced]. Einträge mit 'type':
     *   text      Bytes außerhalb von Sätzen ('bytes'); 'unsynced': Art unbekannt
     *   values    'alarm', 'time' (null: ohne Zeit), 'values' (Liste aus value())
     *   transfer  'result'
     *   break     BREAK ohne offenen Satz
     *   dropped   nicht beendeter Satz ('bytes') und Anlass ('reason')
     *   invalid   Bytes, die keiner Regel folgen ('bytes', 'reason')
     */
    static function decode(string $data, bool $synced = true, bool $final = false): array
    {
        $items = [];
        $rest = '';
        $pos = 0;
        $end = strlen($data);
        while ($pos < $end) {
            $start = strpos($data, "\xFE", $pos);
            if (!$synced) {
                // Im Satz, dessen Anfang fehlt: seine Escapes sind keine Codes.
                while ($start !== false && $start + 1 < $end && ord($data[$start + 1]) <= 1) {
                    $start = strpos($data, "\xFE", $start + 2);
                }
            }
            if ($start === false) $start = $end;
            if ($start > $pos) {
                $text = substr($data, $pos, $start - $pos);
                $items[] = ['type' => 'text', 'bytes' => $text, 'unsynced' => !$synced];
                if ($start === $end) $synced = $synced || self::isText($text);
                $pos = $start;
                continue;
            }
            if ($start + 1 >= $end) {
                $rest = substr($data, $start);
                break;
            }
            $synced = true;
            $code = ord($data[$start + 1]);
            if ($code === self::ESC) {
                // Einzelnes ESC; das zweite kann ein Code-Anfang sein.
                $items[] = ['type' => 'invalid', 'bytes' => "\xFE", 'reason' => 'ESC ohne Code'];
                $pos = $start + 1;
                continue;
            }
            $pos = $start + 2;
            if ($code <= 1) {
                $items[] = ['type' => 'invalid', 'bytes' => substr($data, $start, 2), 'reason' => 'Escape außerhalb eines Satzes'];
            } elseif ($code === self::BREAK) {
                $items[] = ['type' => 'break'];
            } elseif ($code === self::TRANSFER_OK) {
                $items[] = ['type' => 'transfer', 'result' => 0];
            } elseif ($code === self::TRANSFER_ERR || isset(self::VALUES[$code & ~self::HK2])) {
                $at = $pos;
                try {
                    if ($code === self::TRANSFER_ERR) {
                        $result = self::number($data, $at, 2);
                        $items[] = ['type' => 'transfer', 'result' => $result >= 0x8000 ? $result - 0x10000 : $result];
                    } else {
                        $items[] = self::record($data, $at, $code);
                    }
                    $pos = $at;
                } catch (\UnexpectedValueException $e) {
                    if ($e->getCode() === self::INCOMPLETE) {
                        $rest = substr($data, $start);
                        break;
                    }
                    $bytes = substr($data, $start, $at - $start);
                    $pos = $at;
                    if ($e->getCode() === self::INTERRUPTED) {
                        $break = ord($data[$at + 1]) === self::BREAK;
                        $items[] = ['type' => 'dropped', 'bytes' => $bytes, 'reason' => $break ? 'BREAK' : 'neuer Satzanfang'];
                        if ($break) $pos = $at + 2;
                    } else {
                        $items[] = ['type' => 'invalid', 'bytes' => $bytes, 'reason' => $e->getMessage()];
                    }
                }
            } else {
                $items[] = ['type' => 'invalid', 'bytes' => substr($data, $start, 2), 'reason' => 'unbekannter Code'];
            }
        }
        if ($final && $rest !== '') {
            $items[] = ['type' => 'dropped', 'bytes' => $rest, 'reason' => 'Dateiende'];
            $rest = '';
        }
        return [$items, $rest, $synced];
    }

    /** Das nächste Byte eines Satzes, ohne Escape. */
    private static function byte(string $data, int &$pos): int
    {
        if ($pos >= strlen($data)) throw new \UnexpectedValueException('', self::INCOMPLETE);
        $byte = ord($data[$pos]);
        if ($byte !== self::ESC) {
            $pos++;
            return $byte;
        }
        if ($pos + 1 >= strlen($data)) throw new \UnexpectedValueException('', self::INCOMPLETE);
        $code = ord($data[$pos + 1]);
        if ($code > 1) throw new \UnexpectedValueException('', self::INTERRUPTED);
        $pos += 2;
        return self::ESC + $code;
    }

    private static function number(string $data, int &$pos, int $bytes): int
    {
        $value = 0;
        while ($bytes--) $value = $value << 8 | self::byte($data, $pos);
        return $value;
    }

    private static function record(string $data, int &$pos, int $code): array
    {
        [$hasTime, $alarm] = self::VALUES[$code & ~self::HK2];
        $record = ['type' => 'values', 'alarm' => $alarm, 'time' => $hasTime ? self::number($data, $pos, 4) : null, 'values' => []];
        $cursor = 0;
        while (true) {
            $control = self::byte($data, $pos);
            if ($control & 0x80) break;
            if ($control === 0) {
                $channel = self::byte($data, $pos);
                if ($channel < $cursor || $channel >= self::CHANNELS_MAX) {
                    throw new \UnexpectedValueException("Kanal $channel nach $cursor", self::INVALID);
                }
                $cursor = $channel;
                continue;
            }
            $count = $control & 0x3F;
            if ($count === 0 || $cursor + $count > self::CHANNELS_MAX) {
                throw new \UnexpectedValueException(sprintf('Block 0x%02X bei Kanal %d', $control, $cursor), self::INVALID);
            }
            $width = $control & 0x40 ? 16 : 32;
            while ($count--) $record['values'][] = self::value($cursor++, $width, self::number($data, $pos, $width >> 3));
        }
        // Erste HK-Maske: HK 90..96. Die zweite (HK 97..99) nur, wenn der Startcode sie ankündigt.
        foreach ([0, 7] as $first) {
            for ($bit = 0; $bit < 7; $bit++) {
                if ($control >> $bit & 1) {
                    $record['values'][] = self::value(self::HK_FIRST + $first + $bit, 16, self::number($data, $pos, 2));
                }
            }
            if ($first || !($code & self::HK2)) break;
            $control = self::byte($data, $pos);
            if ($control < 0x81 || $control > 0x87) {
                throw new \UnexpectedValueException(sprintf('zweite HK-Maske 0x%02X', $control), self::INVALID);
            }
        }
        return $record;
    }

    /**
     * Ein float16/float32 eines Satzes. 'error': Fehlercode statt Zahl;
     * 'state' ist dann der Firmwarestatus (z. B. -2143) oder null, wenn die
     * Nummer nicht übertragen wurde (Code 0, oder float32-Code über 1023).
     * 'value' ist null bei Fehlern, NaN und ±Inf wie in den Bits.
     */
    static function value(int $channel, int $width, int $bits): array
    {
        $error = $width === 16 ? ($bits & 0xFC00) === 0xF800 : ($bits & 0xFF800000) === 0xFF000000;
        $code = $error ? $bits & ($width === 16 ? 0x03FF : 0x007FFFFF) : null;
        $state = $error && $code >= 1 && $code <= 1023 ? -(self::ERR_BASE + $code - 1) : null;
        if ($error) {
            $value = null;
            $text = $state === null ? 'Err?' : 'Err' . -$state;
        } else {
            $value = $width === 16 ? self::half($bits) : unpack('G', pack('N', $bits))[1];
            $text = self::numberText($width, $bits);
        }
        return ['channel' => $channel, 'width' => $width, 'bits' => $bits, 'error' => $error,
            'code' => $code, 'state' => $state, 'value' => $value, 'text' => $text];
    }

    private static function half(int $bits): float
    {
        $magnitude = $bits & 0x7FFF;
        if ($magnitude > 0x7C00) return NAN;
        $value = $magnitude === 0x7C00 ? INF : self::magnitude(16, $magnitude);
        return $bits & 0x8000 ? -$value : $value;
    }

    /** Wert der Betragsbits; Unendlich zählt als nächste Zweierpotenz. */
    private static function magnitude(int $width, int $bits): float
    {
        if ($width === 16) {
            if ($bits >= 0x7C00) return 65536.0;
            $exponent = $bits >> 10;
            $mantissa = $bits & 0x3FF;
            return $exponent ? (1024 + $mantissa) * 2.0 ** ($exponent - 25) : $mantissa * 2.0 ** -24;
        }
        return $bits >= 0x7F800000 ? 2.0 ** 128 : unpack('G', pack('N', $bits))[1];
    }

    /**
     * Ganze Zahlen unverändert, sonst die kürzeste Dezimalzahl, die genau
     * diese Bits ergibt (20.796875 als float16 ist "20.8").
     */
    static function numberText(int $width, int $bits): string
    {
        $sign = $bits >> ($width - 1) ? '-' : '';
        $bits &= (1 << ($width - 1)) - 1;
        $infinity = $width === 16 ? 0x7C00 : 0x7F800000;
        if ($bits > $infinity) return 'nan';
        if ($bits === $infinity) return $sign . 'inf';
        $value = self::magnitude($width, $bits);
        if ($value == 0.0) return '0';
        if ($value < 1e15 && $value == floor($value)) return $sign . sprintf('%.0f', $value);
        // Bis zur Mitte zu den Nachbarn.
        $low = ($value + self::magnitude($width, $bits - 1)) / 2;
        $high = ($value + self::magnitude($width, $bits + 1)) / 2;
        for ($digits = 1; $digits < 18; $digits++) {
            $text = sprintf('%.' . ($digits - 1) . 'e', $value);
            if ($low < (float)$text && (float)$text < $high) break;
        }
        // Eine Stelle mehr, wenn die Zahl damit genau dasteht (16.125 statt 16.12).
        $exact = sprintf('%.' . $digits . 'e', $value);
        if ((float)$exact === $value) $text = $exact;
        [$mantissa, $exponent] = explode('e', $text);
        $exponent = (int)$exponent;
        $digits = rtrim(str_replace('.', '', $mantissa), '0');
        $count = strlen($digits);
        if ($exponent < -7 || $exponent >= 21) {
            return $sign . $digits[0] . ($count > 1 ? '.' . substr($digits, 1) : '') . 'e' . $exponent;
        }
        if ($exponent < 0) return $sign . '0.' . str_repeat('0', -$exponent - 1) . $digits;
        if ($exponent >= $count - 1) return $sign . $digits . str_repeat('0', $exponent - $count + 1);
        return $sign . substr($digits, 0, $exponent + 1) . '.' . substr($digits, $exponent + 1);
    }

    /** UTF-8 ohne Steuerzeichen außer Zeilenenden und Tabulator. */
    static function isText(string $s): bool
    {
        return preg_match('//u', $s) === 1 && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $s);
    }

    /**
     * Ab welchem Byte $s bis zum Ende Text ist (isText). Ein Ausschnitt kann
     * mitten in einem Satz oder in einem UTF-8-Zeichen beginnen; die Zeilen
     * dahinter sind trotzdem lesbar. strlen($s), wenn am Ende kein Text steht.
     */
    static function textStart(string $s): int
    {
        static $run = '/(?:[\x09\x0a\x0d\x20-\x7e]|[\xc2-\xdf][\x80-\xbf]|\xe0[\xa0-\xbf][\x80-\xbf]'
            . '|[\xe1-\xec\xee\xef][\x80-\xbf]{2}|\xed[\x80-\x9f][\x80-\xbf]|\xf0[\x90-\xbf][\x80-\xbf]{2}'
            . '|[\xf1-\xf3][\x80-\xbf]{3}|\xf4[\x80-\x8f][\x80-\xbf]{2})++/';
        if (!preg_match_all($run, $s, $found, PREG_OFFSET_CAPTURE)) return strlen($s);
        [$text, $start] = end($found[0]);
        return $start + strlen($text) === strlen($s) ? $start : strlen($s);
    }

    /** Ein Satz, wie ihn der Logger im Textformat schreibt; '-' steht für "ohne Zeit". */
    static function recordText(array $item): string
    {
        if ($item['type'] === 'transfer') {
            return $item['result'] === 0 ? '<TRANSF.OK>' : '<TRANSF.ERR:' . $item['result'] . '>';
        }
        $text = '!' . ($item['alarm'] ? '*' : '') . ($item['time'] ?? '-');
        foreach ($item['values'] as $v) $text .= ' ' . $v['channel'] . ':' . $v['text'];
        return $text;
    }

    /**
     * Anzeige: je Zeile [Art, Text]. Art 't': Textzeile der Datei, 'b':
     * decodierter Binärsatz, '?': Hinweis auf Bytes, die kein Satz wurden.
     */
    static function lines(array $items): array
    {
        $lines = [];
        $hex = static fn(string $s) => implode(' ', str_split(bin2hex(substr($s, 0, 64)), 2)) . (strlen($s) > 64 ? ' …' : '');
        foreach ($items as $item) {
            switch ($item['type']) {
                case 'text':
                    $bytes = $item['bytes'];
                    $skip = self::isText($bytes) ? 0 : self::textStart($bytes);
                    if ($skip > 0) {
                        $lines[] = ['?', $skip . ' Byte ohne Satzanfang'
                            . ($item['unsynced'] ? ' (Ausschnitt beginnt mitten in einem Satz oder Zeichen)' : '')
                            . ': ' . $hex(substr($bytes, 0, $skip))];
                    }
                    if ($skip < strlen($bytes)) {
                        $parts = explode("\n", str_replace("\r", '\\r', substr($bytes, $skip)));
                        if (end($parts) === '') array_pop($parts);
                        foreach ($parts as $part) $lines[] = ['t', $part];
                    }
                    break;
                case 'values':
                case 'transfer':
                    $lines[] = ['b', self::recordText($item)];
                    break;
                case 'dropped':
                    $lines[] = ['?', 'Unvollständiger Binärsatz verworfen (' . $item['reason'] . '): ' . $hex($item['bytes'])];
                    break;
                case 'invalid':
                    $lines[] = ['?', 'Ungültig (' . $item['reason'] . '): ' . $hex($item['bytes'])];
                    break;
            }
        }
        return $lines;
    }
}
