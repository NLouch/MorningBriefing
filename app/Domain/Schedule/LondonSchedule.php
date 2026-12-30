<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Schedule;

final class LondonSchedule
{
    public function resolveLocal(string $localDate, string $hhmm, string $timezone = 'Europe/London'): \DateTimeImmutable
    {
        $tz = new \DateTimeZone($timezone);
        $utc = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable($localDate . ' 00:00:00', $tz);
        $end = $start->modify('+1 day');
        $from = $start->getTimestamp();
        $to = $end->getTimestamp();
        $wall = (new \DateTimeImmutable($localDate . ' ' . $hhmm . ':00', $utc))->getTimestamp();
        $offsets = [];
        foreach ($tz->getTransitions($from, $to) ?: [] as $t) {
            $offsets[(int) $t['offset']] = true;
        }
        $matches = [];
        foreach (array_keys($offsets) as $offset) {
            $at = $wall - $offset;
            $local = (new \DateTimeImmutable('@' . $at))->setTimezone($tz);
            if ($at >= $from && $at < $to && $local->format('Y-m-d H:i') === $localDate . ' ' . $hhmm) {
                $matches[$at] = $local;
            }
        }
        if ($matches !== []) {
            ksort($matches);
            return reset($matches);
        }

        $probe = new \DateTimeImmutable($localDate . ' 00:00:00', $tz);
        for ($i = 0; $i < 24 * 60; $i++) {
            $slot = $probe->modify('+' . $i . ' minutes');
            if ($slot->format('Y-m-d') !== $localDate) {
                break;
            }
            if ($slot->format('H:i') > $hhmm) {
                return $slot;
            }
        }
        throw new \RuntimeException('Unable to resolve local time ' . $localDate . ' ' . $hhmm);
    }

    public function instanceKey(?int $scheduleId, string $localDate, string $editionType, ?string $specialId = null): string
    {
        if ($editionType === 'standard') {
            return sprintf('std:%d:%s', $scheduleId ?? 0, $localDate);
        }
        return sprintf('spc:%s:%s:%s', $scheduleId ?? 0, $localDate, $specialId ?? 'manual');
    }

    public function isDue(\DateTimeImmutable $nowUtc, \DateTimeImmutable $startUtc): bool
    {
        return $nowUtc >= $startUtc;
    }
}
