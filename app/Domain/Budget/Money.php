<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Budget;

final class Money
{
    public static function gbpFromMicros(int $micros): string
    {
        $sign = $micros < 0 ? '-' : '';
        $abs = abs($micros);
        $pounds = intdiv($abs, 1_000_000);
        $pence = intdiv($abs % 1_000_000, 10_000);
        return sprintf('%s£%s.%02d', $sign, number_format($pounds), $pence);
    }

    /** Parses a pound amount such as "12.50" into micros without floats. */
    public static function microsFromGbp(string $input): ?int
    {
        $input = (string) preg_replace('/^£/u', '', str_replace(',', '', trim($input)));
        if (preg_match('/^(\d{1,6})(?:\.(\d{1,6}))?$/', $input, $m) !== 1) {
            return null;
        }
        $fraction = str_pad($m[2] ?? '', 6, '0');
        return (int) $m[1] * 1_000_000 + (int) $fraction;
    }

    /** Exact pound value for form fields and small prices. */
    public static function exactGbp(int $micros): string
    {
        $fraction = rtrim(str_pad((string) ($micros % 1_000_000), 6, '0', STR_PAD_LEFT), '0');
        return intdiv($micros, 1_000_000) . '.' . str_pad($fraction, 2, '0');
    }

    public static function wouldExceed(?int $limitMicros, int $committed, int $reserved, int $proposed): bool
    {
        if ($limitMicros === null) {
            return true;
        }
        return ($committed + $reserved + $proposed) > $limitMicros;
    }
}
