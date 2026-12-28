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

    public static function wouldExceed(?int $limitMicros, int $committed, int $reserved, int $proposed): bool
    {
        if ($limitMicros === null) {
            return true;
        }
        return ($committed + $reserved + $proposed) > $limitMicros;
    }
}
