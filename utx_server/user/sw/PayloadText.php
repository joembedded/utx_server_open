<?php
declare(strict_types=1);
namespace Utx;

require_once __DIR__ . '/UtdDecode.php';

/** Read-only diagnostics of complete, authenticated application blocks. */
final class PayloadText
{
    private int $pos = 0;
    private array $lines = [];
    /** Stand der zuletzt gezeigten .utd-Datei, siehe decode(). */
    private ?array $utd = null;

    private function __construct(private string $bytes) {}

    /**
     * $utd: Stand der zuletzt gezeigten .utd-Datei des Geräts (Name, CTIME,
     * Positionen und der Rest eines am Blockende offenen Binärsatzes). Wer
     * ihn zwischen den Blöcken aufbewahrt, bekommt Sätze über Blockgrenzen
     * hinweg vollständig angezeigt; ohne ihn steht jeder Block für sich.
     */
    static function decode(string $payload, bool $reply, ?array &$utd = null): ?string
    {
        if ($payload === '') return null;
        $known = $reply ? ['t', 'z', 'r', 'g', 'a', 'b', 'c', 'x'] : ['S', 'F', 'D', 'G', '@', 'A', 'B', 'C', 'X'];
        if (!in_array($payload[0], $known, true) && !self::isText($payload)) return null;
        $d = new self($payload);
        $d->utd = self::utdValid($utd) ? $utd : null;
        $d->lines[] = 'Richtung: ' . ($reply ? 'Server -> IoT-Gerät' : 'IoT-Gerät -> Server');
        $d->lines[] = 'Vollständiger Payload-Block: ' . strlen($payload) . ' Byte; Zahlen: Big Endian.';
        try {
            while ($d->left()) {
                $offset = $d->pos;
                $wire = $d->take(1);
                $d->lines[] = '';
                $d->lines[] = 'Offset ' . $offset . ': Wire ' . self::quote($wire);
                if ((!$reply && in_array($wire, ['S', 'F', 'D'], true)) || ($reply && $wire === 'g')) {
                    $n = $d->uint(4);
                    $d->lines[] = 'Body-Länge: ' . $n . ' Byte';
                    $body = new self($d->take($n));
                    $body->utd = &$d->utd;
                    try {
                        if ($wire === 'S') $body->status();
                        elseif ($wire === 'D') $body->directory();
                        else $body->file($wire);
                    } catch (\UnexpectedValueException $e) {
                        $body->lines[] = 'DEKODIERFEHLER bei Body-Offset ' . $body->pos . ': ' . $e->getMessage();
                        $body->data($body->take($body->left()), 'Restbytes');
                    }
                    array_push($d->lines, ...$body->lines);
                } elseif ($reply && $wire === 't') {
                    $d->lines[] = 'Serverzeit: ' . self::time($d->uint(4), false);
                } elseif ($reply && $wire === 'r') {
                    $n = $d->uint(1);
                    $d->lines[] = 'Bestätigung anfordern; Wiederholungen: ' . $n
                        . ($n <= 3 ? ' (1 Erstversuch + bis zu ' . $n . ' Wiederholungen ohne Antwort).' : ' (UNGÜLTIG: Firmware akzeptiert nur 0 bis 3).');
                    $d->lines[] = 'Gerät quittiert nach Kommandobearbeitung mit S / Statusbit 8 oder 16; r ist kein Geräte-Request.';
                } elseif ($reply && $wire === 'z') {
                    $n = $d->uint(2);
                    $text = $d->take($n);
                    $d->lines[] = 'Serverkommandos, Textlänge: ' . $n . ' Byte';
                    if ($n > 512 || preg_match('/[^\x20-\x7e]/', $text)) {
                        $d->lines[] = 'WARNUNG: Firmware verlangt höchstens 512 Byte druckbares ASCII.';
                    }
                    $d->data($text, 'Kommandostring');
                    if ($n <= 512) foreach (explode('|', $text) as $cmd) {
                        if (trim($cmd) !== '') $d->lines[] = '  Kommando: ' . self::quote(trim($cmd));
                    }
                } elseif (!$reply && $wire === 'G') {
                    $d->lines[] = 'Server-Abfrage G (Server-/Tester-Erweiterung; kein regulärer Firmware-Workerblock).';
                    $d->data($d->take($d->left()), 'Zusatzdaten');
                } else {
                    $test = in_array($wire, $reply ? ['a', 'b', 'c', 'x'] : ['@', 'A', 'B', 'C', 'X'], true);
                    $d->lines[] = $test ? 'Test-/Demo-Payload; restliche Bytes ohne eigene Teil-Längen.' : 'Unbekanntes Wire-Byte; nur Textdarstellung, keine Protokollinterpretation.';
                    $d->data($d->take($d->left()), 'Inhalt');
                }
            }
        } catch (\UnexpectedValueException $e) {
            $d->lines[] = 'DEKODIERFEHLER bei Payload-Offset ' . $d->pos . ': ' . $e->getMessage();
            $d->data($d->take($d->left()), 'Restbytes');
        }
        $utd = $d->utd;
        return implode("\n", $d->lines) . "\n";
    }

    private function status(): void
    {
        while ($this->left()) {
            $tag = $this->take(1);
            $this->lines[] = 'Status-Teil ' . self::quote($tag) . ':';
            switch ($tag) {
                case '0':
                    $flags = $this->uint(1);
                    $this->lines[] = '  STATUS: ' . self::bits($flags, [1 => 'BOOT', 2 => 'NOSESSION', 4 => 'ALARM', 8 => 'ACKNOWLEDGE', 16 => 'NOT_ACKNOWLEDGED', 32 => 'MODEM_REBOOT']);
                    if ($flags & 16) $this->lines[] = '  Ergebnis: nicht bestätigt (hat Vorrang vor ACKNOWLEDGE).';
                    elseif ($flags & 8) $this->lines[] = '  Ergebnis: bestätigt; kein einzelner Shell-Rückgabecode.';
                    if ($flags & 32) $this->lines[] = '  Modem: seit dem letzten quittierten Status neu gestartet; ICCID und Zelle folgen erneut.';
                    $this->lines[] = '  COOKIE: ' . $this->uint(4);
                    $this->lines[] = '  RUNTIME_SEC: ' . $this->uint(4) . ' s';
                    $fw = $this->uint(2);
                    $this->lines[] = '  FW: ' . ($fw >> 11) . '.' . (($fw >> 5) & 31) . '.' . ($fw & 31) . ' (Rohwert ' . $fw . ')';
                    $type = $this->uint(2);
                    $this->lines[] = '  DEVTYPE: ' . $type . ($type < 100 ? ' (Testgerät)' : ' (Produktion)');
                    break;
                case '1':
                    $this->lines[] = '  ICCID: ' . self::quote($this->cstring());
                    break;
                case '2':
                    $digits = $this->uint(1);
                    $code = $this->uint(4);
                    $operator = str_pad((string)$code, min($digits, 10), '0', STR_PAD_LEFT);
                    $this->lines[] = '  OP_DIGITS: ' . $digits . '; OP_CODE: ' . $code . ' (Netzkennung ' . $operator . ')';
                    $this->lines[] = '  TAC: ' . $this->uint(2);
                    $this->lines[] = '  CI: ' . $this->uint(4);
                    break;
                case '3':
                    foreach (['RSRP_DBM' => 'dBm', 'RSRQ_DB' => 'dB'] as $name => $unit) {
                        $v = $this->uint(2);
                        $v = $v >= 32768 ? $v - 65536 : $v;
                        $this->lines[] = '  ' . $name . ': ' . ($v === -32768 ? 'unbekannt (-32768)' : $v . ' ' . $unit);
                    }
                    break;
                case '4':
                    $lat = unpack('G', $this->take(4))[1];
                    $lng = unpack('G', $this->take(4))[1];
                    $t = $this->uint(2);
                    $t = $t >= 32768 ? $t - 65536 : $t;
                    if ($t >= 0) {
                        $this->lines[] = '  LAT: ' . self::degrees($lat) . '; LNG: ' . self::degrees($lng);
                        $this->lines[] = '  TTFF: ' . $t . ' s bis zur ersten Position';
                    } elseif ($t >= -255) {
                        $this->lines[] = '  Keine Position; TTFF: ' . $t . ' = letzter #GNSSFIX-Wert '
                            . self::bits(-$t, [1 => 'zu wenige Satelliten', 2 => 'zu wenige Ephemeriden', 4 => 'Berechnung unmöglich',
                                8 => 'DOP zu hoch', 16 => 'SSR zu hoch', 32 => 'Genauigkeit zu gering', 64 => 'Höhe außerhalb', 128 => 'Integritätsprüfung']);
                    } else {
                        $this->lines[] = '  Keine Position; TTFF: ' . $t . ' = Fehlercode der Firmware (TB_*).';
                    }
                    break;
                default:
                    throw new \UnexpectedValueException('Unbekannter S-Tag; Länge nicht bekannt, restlichen S-Body nicht interpretieren.');
            }
        }
    }

    private function file(string $wire): void
    {
        $name = $this->cstring();
        $flags = $this->uint(1);
        $this->lines[] = 'Dateiname: ' . self::quote($name);
        $this->lines[] = 'FLAGS: ' . self::fileFlags($flags);
        if ($wire === 'F') {
            $ctime = $this->uint(4);
            $offset = $this->uint(4);
            $this->lines[] = 'CTIME: ' . self::time($ctime);
            if ($flags === 0 && $ctime === 0xffffffff && $offset === 0 && !$this->left()) {
                $this->lines[] = 'Datei fehlt auf dem Gerät (definierter F-Fehlindikator).';
            }
        } else {
            $this->lines[] = 'Am Gerät wirksame FLAGS: nur CRC (16) und EXT_SYNC (64).';
            $offset = $this->uint(4);
            $length = $this->uint(4);
            $crc = $this->uint(4);
            $this->lines[] = 'FILE_LEN: ' . $length . ' Byte';
            $this->lines[] = 'CRC32: ' . self::crc($crc);
            if ($offset + $this->left() > $length) $this->lines[] = 'WARNUNG: Datenbereich überschreitet FILE_LEN.';
            if ($offset === 0) $this->lines[] = 'Datei neu anlegen / vorhandene Datei ersetzen.';
            if ($offset + $this->left() === $length) $this->lines[] = 'Letzter Dateiblock; Gerät prüft ggf. CRC und schließt die Datei.';
        }
        $this->lines[] = 'POS0: ' . $offset . '; DATA: ' . $this->left() . ' Byte; nächster Offset: ' . ($offset + $this->left());
        $data = $this->take($this->left());
        if ($wire === 'F' && str_ends_with(strtolower($name), '.utd')) $this->utd($data, $name, $ctime, $offset);
        else $this->data($data, 'Dateiinhalt');
    }

    private static function utdValid(?array $utd): bool
    {
        if (!is_string($utd['name'] ?? null) || !is_int($utd['ctime'] ?? null)
            || !is_int($utd['pos'] ?? null) || !is_int($utd['next'] ?? null)) return false;
        foreach (['in', 'out'] as $side) {
            if (!is_string($utd[$side]['carry'] ?? null) || !is_bool($utd[$side]['synced'] ?? null)) return false;
        }
        return true;
    }

    /**
     * Inhalt einer .utd-Logdatei: Textzeilen wie bisher, Binärsätze
     * (UtdDecode) als die Textzeile, die der Logger im Textformat schriebe.
     */
    private function utd(string $s, string $name, int $ctime, int $offset): void
    {
        $in = ['carry' => '', 'synced' => $offset === 0];
        $last = $this->utd;
        if (is_array($last) && $last['name'] === $name && $last['ctime'] === $ctime) {
            // Fortsetzung am Ende des vorigen Blocks, oder derselbe Block noch einmal.
            if ($offset === $last['next']) $in = $last['out'];
            elseif ($offset === $last['pos']) $in = $last['in'];
        }
        $carry = base64_decode($in['carry'], true) ?: '';
        [$items, $rest, $synced] = UtdDecode::decode($carry . $s, $in['synced']);
        $this->utd = ['name' => $name, 'ctime' => $ctime, 'pos' => $offset, 'in' => $in,
            'next' => $offset + strlen($s), 'out' => ['carry' => base64_encode($rest), 'synced' => $synced]];
        if ($carry === '' && $rest === '' && !str_contains($s, "\xFE")) {
            $this->data($s, 'Dateiinhalt'); // nur Text: wie jede andere Datei
            return;
        }
        $lines = UtdDecode::lines($items);
        $records = count(array_filter($lines, static fn($line) => $line[0] === 'b'));
        $this->lines[] = 'Dateiinhalt: ' . strlen($s) . ' Byte; ' . $records
            . ($records === 1 ? ' Binärsatz' : ' Binärsätze') . ' als Text dargestellt (Zeilen mit ">").';
        if ($carry !== '') {
            $this->lines[] = '  [' . strlen($carry) . ' Byte eines offenen Satzes aus dem Block davor vorangestellt.]';
        }
        foreach (array_slice($lines, 0, 1000) as [$kind, $text]) {
            $this->lines[] = '  ' . ['t' => '|', 'b' => '>', '?' => '?'][$kind] . ' ' . $text;
        }
        if (count($lines) > 1000) $this->lines[] = '  [Vorschau gekürzt; vollständige Originalbytes stehen in payload_b64.]';
        if ($rest !== '') {
            $this->lines[] = '  [Block endet in einem Satz: ' . strlen($rest) . ' Byte warten auf den nächsten Block.]';
        }
    }

    private function directory(): void
    {
        $this->lines[] = 'DISK_SIZE: ' . $this->uint(4) . ' Byte';
        $this->lines[] = 'DISK_AVAIL: ' . $this->uint(4) . ' Byte';
        $this->lines[] = 'FORMAT_TIME: ' . self::time($this->uint(4));
        $count = 0;
        while ($this->left()) {
            $this->lines[] = 'Datei ' . (++$count) . ': ' . self::quote($this->cstring());
            $this->lines[] = '  FLAGS: ' . self::fileFlags($this->uint(1));
            $n = $this->uint(4);
            $this->lines[] = '  LEN: ' . ($n === 0xffffffff ? 'unbekannt (4294967295)' : $n . ' Byte');
            $this->lines[] = '  CTIME: ' . self::time($this->uint(4));
            $this->lines[] = '  CRC32: ' . self::crc($this->uint(4));
        }
        $this->lines[] = 'Verzeichniseinträge: ' . $count;
    }

    private function left(): int { return strlen($this->bytes) - $this->pos; }

    private function take(int $n): string
    {
        if ($n > $this->left()) throw new \UnexpectedValueException('Benötigt ' . $n . ' Byte, vorhanden ' . $this->left() . '.');
        $s = substr($this->bytes, $this->pos, $n);
        $this->pos += $n;
        return $s;
    }

    private function uint(int $n): int
    {
        return unpack([1 => 'C', 2 => 'n', 4 => 'N'][$n], $this->take($n))[1];
    }

    private function cstring(): string
    {
        $end = strpos($this->bytes, "\0", $this->pos);
        if ($end === false) throw new \UnexpectedValueException('NUL-Abschluss fehlt.');
        $s = $this->take($end - $this->pos);
        $this->take(1);
        return $s;
    }

    private static function quote(string $s): string
    {
        return json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function isText(string $s): bool
    {
        return preg_match('//u', $s) === 1 && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $s);
    }

    private function data(string $s, string $label): void
    {
        $this->lines[] = $label . ': ' . strlen($s) . ' Byte';
        if ($s === '') return;
        if (self::isText($s)) {
            $preview = mb_strcut($s, 0, 2048, 'UTF-8');
            foreach (explode("\n", str_replace("\r", '\\r', $preview)) as $line) $this->lines[] = '  | ' . $line;
        } else {
            $preview = substr($s, 0, 128);
            $this->lines[] = '  Binärdaten; kein bekanntes inneres Datenformat. Hex: ' . implode(' ', str_split(bin2hex($preview), 2));
        }
        if (strlen($preview) < strlen($s)) $this->lines[] = '  [Vorschau gekürzt; vollständige Originalbytes stehen in payload_b64.]';
    }

    private static function degrees(float $v): string
    {
        return is_finite($v) ? sprintf('%.6f°', $v) : 'ungültig';
    }

    private static function bits(int $value, array $names): string
    {
        $out = []; $mask = 0;
        foreach ($names as $bit => $name) { $mask |= $bit; if ($value & $bit) $out[] = $name; }
        if ($value & ~$mask) $out[] = 'unbekannte Bits ' . ($value & ~$mask);
        return $value . sprintf(' (0x%02X', $value) . ($out ? '; ' . implode(', ', $out) : '; keine') . ')';
    }

    private static function fileFlags(int $flags): string
    {
        return self::bits($flags, [1 => 'READ', 2 => 'CREATE', 4 => 'WRITE', 8 => 'RAW', 16 => 'CRC', 32 => 'UNCLOSED', 64 => 'EXT_SYNC', 128 => 'RES']);
    }

    private static function time(int $n, bool $sentinel = true): string
    {
        if ($sentinel && $n === 0xffffffff) return '4294967295 (nicht gesetzt / unbekannt)';
        if ($n < 1000000000) return $n . ' s (Laufzeit / keine plausible Unixzeit)';
        return $n . ' = ' . gmdate('Y-m-d H:i:s', $n) . ' UTC';
    }

    private static function crc(int $n): string
    {
        return $n . sprintf(' (0x%08X', $n) . ($n === 0xffffffff ? '; keine CRC / Leerdatei' : '; JESFS = Komplement des Standard-CRC32') . ')';
    }
}
