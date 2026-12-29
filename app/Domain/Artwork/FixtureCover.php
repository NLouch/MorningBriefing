<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Artwork;

/**
 * Dependency-free renderer for a labelled fixture cover image.
 * Output is an indexed PNG built with the core hash extension.
 */
final class FixtureCover
{
    public const SIZE = 600;
    public const VERSION = 'fixture-cover-v1';

    private const BG = 0;
    private const SURFACE = 1;
    private const INK = 2;
    private const MUTED = 3;
    private const ACCENT = 4;
    private const WARM = 5;
    private const ON_WARM = 6;
    private const STRIPE = 7;

    private const MONTHS = [1 => 'JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

    /** 5x7 glyphs, one byte per row, low five bits used. */
    private const GLYPHS = [
        'A' => [14, 17, 17, 31, 17, 17, 17], 'B' => [30, 17, 17, 30, 17, 17, 30], 'C' => [14, 17, 16, 16, 16, 17, 14],
        'D' => [30, 17, 17, 17, 17, 17, 30], 'E' => [31, 16, 16, 30, 16, 16, 31], 'F' => [31, 16, 16, 30, 16, 16, 16],
        'G' => [14, 17, 16, 23, 17, 17, 15], 'H' => [17, 17, 17, 31, 17, 17, 17], 'I' => [14, 4, 4, 4, 4, 4, 14],
        'J' => [7, 2, 2, 2, 2, 18, 12], 'K' => [17, 18, 20, 24, 20, 18, 17], 'L' => [16, 16, 16, 16, 16, 16, 31],
        'M' => [17, 27, 21, 21, 17, 17, 17], 'N' => [17, 17, 25, 21, 19, 17, 17], 'O' => [14, 17, 17, 17, 17, 17, 14],
        'P' => [30, 17, 17, 30, 16, 16, 16], 'Q' => [14, 17, 17, 17, 21, 18, 13], 'R' => [30, 17, 17, 30, 20, 18, 17],
        'S' => [15, 16, 16, 14, 1, 1, 30], 'T' => [31, 4, 4, 4, 4, 4, 4], 'U' => [17, 17, 17, 17, 17, 17, 14],
        'V' => [17, 17, 17, 17, 17, 10, 4], 'W' => [17, 17, 17, 21, 21, 21, 10], 'X' => [17, 17, 10, 4, 10, 17, 17],
        'Y' => [17, 17, 10, 4, 4, 4, 4], 'Z' => [31, 1, 2, 4, 8, 16, 31],
        '0' => [14, 17, 19, 21, 25, 17, 14], '1' => [4, 12, 4, 4, 4, 4, 14], '2' => [14, 17, 1, 2, 4, 8, 31],
        '3' => [31, 2, 4, 2, 1, 17, 14], '4' => [2, 6, 10, 18, 31, 2, 2], '5' => [31, 16, 30, 1, 1, 17, 14],
        '6' => [6, 8, 16, 30, 17, 17, 14], '7' => [31, 1, 2, 4, 8, 8, 8], '8' => [14, 17, 17, 14, 17, 17, 14],
        '9' => [14, 17, 17, 15, 1, 2, 12],
        ' ' => [0, 0, 0, 0, 0, 0, 0], '-' => [0, 0, 0, 31, 0, 0, 0], '.' => [0, 0, 0, 0, 0, 12, 12],
        ',' => [0, 0, 0, 0, 12, 4, 8], ':' => [0, 12, 12, 0, 12, 12, 0], "'" => [4, 4, 8, 0, 0, 0, 0],
        '&' => [12, 18, 20, 8, 21, 18, 13], '/' => [1, 1, 2, 4, 8, 16, 16], '!' => [4, 4, 4, 4, 4, 0, 4],
        '?' => [14, 17, 1, 2, 4, 0, 4],
    ];

    /** @var list<string> */
    private array $rows;

    /** @var list<array{int,int,int}> */
    private array $palette;

    private function __construct(string $canvas, string $accent)
    {
        $bg = self::rgb($canvas);
        $ink = self::contrastFor($bg);
        $accentRgb = self::rgb($accent);
        if (self::contrast($accentRgb, $bg) < 1.8) {
            $accentRgb = self::mix($bg, $ink, 0.7);
        }
        $warm = self::rgb('#D7B887');
        $this->palette = [
            self::BG => $bg,
            self::SURFACE => self::mix($bg, $ink, 0.08),
            self::INK => $ink,
            self::MUTED => self::mix($bg, $ink, 0.68),
            self::ACCENT => $accentRgb,
            self::WARM => $warm,
            self::ON_WARM => self::rgb('#101922'),
            self::STRIPE => self::mix($bg, $accentRgb, 0.45),
        ];
        $this->rows = array_fill(0, self::SIZE, str_repeat(chr(self::BG), self::SIZE));
    }

    /**
     * @param array<string, mixed> $programme
     * @return array{wordmark:string,date:string,canvas:string,accent:string}
     */
    public static function inputs(array $programme, string $localDate): array
    {
        $wordmark = '';
        foreach (['wordmark', 'name'] as $key) {
            $value = $programme[$key] ?? '';
            $wordmark = is_string($value) ? self::text($value) : '';
            if ($wordmark !== '') {
                break;
            }
        }
        return [
            'wordmark' => $wordmark !== '' ? $wordmark : 'THE MORNING BRIEF',
            'date' => self::date($localDate),
            'canvas' => self::hex($programme['canvas'] ?? null, '#101922'),
            'accent' => self::hex($programme['accent'] ?? null, '#1CB9A5'),
        ];
    }

    /** @param array{wordmark:string,date:string,canvas:string,accent:string} $inputs */
    public static function png(array $inputs): string
    {
        $cover = new self($inputs['canvas'], $inputs['accent']);
        $seed = hash('sha256', $inputs['wordmark'] . '|' . $inputs['date'], true);

        // Neutral shapes: a soft sun and a row of pillars, placed by the date.
        $cx = 360 + (ord($seed[0]) % 110);
        $cy = 262 + (ord($seed[1]) % 30);
        $cover->circle($cx, $cy, 100, self::SURFACE);
        $cover->ring($cx, $cy, 100, 8, self::ACCENT);
        for ($i = 0; $i < 14; $i++) {
            $height = 40 + (ord($seed[$i + 2]) % 110);
            $cover->rect(48 + $i * 37, 320 - $height, 20, $height, self::STRIPE);
        }

        // Wordmark.
        $lines = self::wrap($inputs['wordmark'], 14);
        $scale = 5;
        $y = 48;
        foreach ($lines as $line) {
            $cover->label(48, $y, $line, $scale, self::INK);
            $y += 7 * $scale + 12;
        }
        $cover->rect(48, $y + 4, 96, 8, self::ACCENT);

        // Fixture banner.
        $cover->rect(0, 320, self::SIZE, 150, self::WARM);
        $cover->centred(338, 'FIXTURE', 10, self::ON_WARM);
        $cover->centred(424, 'TEST MATERIAL', 4, self::ON_WARM);

        $cover->label(48, 496, $inputs['date'], 5, self::INK);
        $cover->label(48, 548, 'NOT FOR PUBLICATION', 3, self::MUTED);
        $cover->rect(0, self::SIZE - 12, self::SIZE, 12, self::ACCENT);

        return $cover->encode('Fixture test material. Not for publication. ' . $inputs['wordmark'] . ', ' . $inputs['date']);
    }

    /** Plain branded cover for hosts without GD. Returns an RGB PNG scaled to $size. @param array{wordmark:string,date:string,canvas:string,accent:string} $inputs */
    public static function plainPng(array $inputs, string $title, int $size): string
    {
        $cover = new self($inputs['canvas'], $inputs['accent']);
        $seed = hash('sha256', $inputs['wordmark'] . '|' . $inputs['date'] . '|' . $title, true);
        $cx = 380 + (ord($seed[0]) % 90);
        $cover->circle($cx, 250, 120, self::SURFACE);
        $cover->ring($cx, 250, 120, 8, self::ACCENT);
        for ($i = 0; $i < 14; $i++) {
            $height = 40 + (ord($seed[$i + 2]) % 120);
            $cover->rect(48 + $i * 37, 380 - $height, 20, $height, self::STRIPE);
        }
        $y = 48;
        foreach (self::wrap($inputs['wordmark'], 16) as $line) {
            $cover->label(48, $y, $line, 5, self::INK);
            $y += 47;
        }
        $cover->rect(48, $y + 4, 96, 8, self::ACCENT);
        $y = 410;
        foreach (self::wrap(self::text($title), 28) as $line) {
            $cover->label(48, $y, $line, 3, self::INK);
            $y += 32;
        }
        $cover->label(48, 520, $inputs['date'], 4, self::MUTED);
        $cover->rect(0, self::SIZE - 12, self::SIZE, 12, self::ACCENT);
        $rgb = array_map(static fn (array $c): string => chr($c[0]) . chr($c[1]) . chr($c[2]), $cover->palette);
        $scan = '';
        $cache = -1;
        $line = '';
        for ($row = 0; $row < $size; $row++) {
            $src = intdiv($row * self::SIZE, $size);
            if ($src !== $cache) {
                $cache = $src;
                $line = "\0";
                $pixels = $cover->rows[$src];
                for ($x = 0; $x < $size; $x++) {
                    $line .= $rgb[ord($pixels[intdiv($x * self::SIZE, $size)])];
                }
            }
            $scan .= $line;
        }
        return "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 2, 0, 0, 0))
            . self::chunk('IDAT', self::compress($scan))
            . self::chunk('IEND', '');
    }

    private static function text(string $value): string
    {
        $value = strtr($value, ['’' => "'", '–' => '-', '—' => '-']);
        $value = strtoupper(substr(trim($value), 0, 200));
        $out = '';
        for ($i = 0, $n = strlen($value); $i < $n; $i++) {
            $out .= isset(self::GLYPHS[$value[$i]]) ? $value[$i] : ' ';
        }
        return trim((string) preg_replace('/\s+/', ' ', $out));
    }

    private static function date(string $localDate): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $localDate, $m) || !isset(self::MONTHS[(int) $m[2]])) {
            throw new \InvalidArgumentException('Fixture cover needs an edition date.');
        }
        return (int) $m[3] . ' ' . self::MONTHS[(int) $m[2]] . ' ' . $m[1];
    }

    /** @return list<string> */
    private static function wrap(string $text, int $max): array
    {
        $lines = explode("\n", wordwrap($text, $max, "\n", true));
        if (count($lines) > 2) {
            $lines = array_slice($lines, 0, 2);
            $lines[1] = rtrim(substr($lines[1], 0, $max - 3)) . '...';
        }
        return $lines;
    }

    private static function width(string $text, int $scale): int
    {
        return max(0, (strlen($text) * 6 - 1) * $scale);
    }

    private function centred(int $y, string $text, int $scale, int $color): void
    {
        $this->label(intdiv(self::SIZE - self::width($text, $scale), 2), $y, $text, $scale, $color);
    }

    private function label(int $x, int $y, string $text, int $scale, int $color): void
    {
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $glyph = self::GLYPHS[$text[$i]] ?? self::GLYPHS[' '];
            foreach ($glyph as $row => $bits) {
                for ($col = 0; $col < 5; $col++) {
                    if ($bits & (16 >> $col)) {
                        $this->rect($x + $col * $scale, $y + $row * $scale, $scale, $scale, $color);
                    }
                }
            }
            $x += 6 * $scale;
        }
    }

    private function rect(int $x, int $y, int $w, int $h, int $color): void
    {
        $left = max(0, $x);
        $right = min(self::SIZE, $x + $w);
        if ($right <= $left) {
            return;
        }
        $fill = str_repeat(chr($color), $right - $left);
        for ($row = max(0, $y), $end = min(self::SIZE, $y + $h); $row < $end; $row++) {
            $this->rows[$row] = substr_replace($this->rows[$row], $fill, $left, $right - $left);
        }
    }

    private function circle(int $cx, int $cy, int $r, int $color): void
    {
        for ($dy = -$r; $dy <= $r; $dy++) {
            $half = (int) sqrt($r * $r - $dy * $dy);
            $this->rect($cx - $half, $cy + $dy, 2 * $half, 1, $color);
        }
    }

    private function ring(int $cx, int $cy, int $r, int $thickness, int $color): void
    {
        $inner = $r - $thickness;
        for ($dy = -$r; $dy <= $r; $dy++) {
            $outer = (int) sqrt($r * $r - $dy * $dy);
            if (abs($dy) >= $inner) {
                $this->rect($cx - $outer, $cy + $dy, 2 * $outer, 1, $color);
                continue;
            }
            $hole = (int) sqrt($inner * $inner - $dy * $dy);
            $this->rect($cx - $outer, $cy + $dy, $outer - $hole, 1, $color);
            $this->rect($cx + $hole, $cy + $dy, $outer - $hole, 1, $color);
        }
    }

    private function encode(string $comment): string
    {
        $palette = '';
        foreach ($this->palette as [$r, $g, $b]) {
            $palette .= chr($r) . chr($g) . chr($b);
        }
        $scanlines = "\0" . implode("\0", $this->rows);
        return "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', pack('NNCCCCC', self::SIZE, self::SIZE, 8, 3, 0, 0, 0))
            . self::chunk('PLTE', $palette)
            . self::chunk('tEXt', "Comment\0" . $comment)
            . self::chunk('IDAT', self::compress($scanlines))
            . self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    private static function compress(string $data): string
    {
        if (function_exists('gzcompress')) {
            $compressed = gzcompress($data, 9);
            if (is_string($compressed)) {
                return $compressed;
            }
        }
        $out = "\x78\x01";
        $blocks = str_split($data, 65535);
        $last = count($blocks) - 1;
        foreach ($blocks as $i => $block) {
            $length = strlen($block);
            $out .= chr($i === $last ? 1 : 0) . pack('vv', $length, $length ^ 0xFFFF) . $block;
        }
        return $out . hash('adler32', $data, true);
    }

    private static function hex(mixed $value, string $default): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtoupper($value) : $default;
    }

    /** @return array{int,int,int} */
    private static function rgb(string $hex): array
    {
        $hex = self::hex($hex, '#101922');
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    /** @param array{int,int,int} $a @param array{int,int,int} $b @return array{int,int,int} */
    private static function mix(array $a, array $b, float $weight): array
    {
        $out = [];
        foreach ([0, 1, 2] as $i) {
            $out[] = (int) round($a[$i] + ($b[$i] - $a[$i]) * $weight);
        }
        return $out;
    }

    /** @param array{int,int,int} $rgb */
    private static function luminance(array $rgb): float
    {
        $c = array_map(static function (int $v): float {
            $s = $v / 255;
            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        }, $rgb);
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    /** @param array{int,int,int} $a @param array{int,int,int} $b */
    private static function contrast(array $a, array $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** @param array{int,int,int} $rgb @return array{int,int,int} */
    private static function contrastFor(array $rgb): array
    {
        $light = self::rgb('#F3F5F5');
        $dark = self::rgb('#101922');
        return self::contrast($light, $rgb) >= self::contrast($dark, $rgb) ? $light : $dark;
    }
}
