<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Schedule;

/** Occurrences of a custom scheduled run, evaluated in Europe/London. */
final class Recurrence
{
    public const TIMEZONE = 'Europe/London';
    public const DAYS = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

    public function __construct(private readonly LondonSchedule $london = new LondonSchedule())
    {
    }

    public static function weekday(string $date): string
    {
        return strtolower((new \DateTimeImmutable($date . ' 12:00:00', new \DateTimeZone('UTC')))->format('D'));
    }

    public static function occursOn(array $s, string $date): bool
    {
        if ($s['repeat_kind'] === 'once') {
            return $s['one_off_date'] === $date;
        }
        return in_array(self::weekday($date), explode(',', (string) $s['weekdays']), true);
    }

    /** @return array{date:string,start:\DateTimeImmutable,cutoff:\DateTimeImmutable,ready:\DateTimeImmutable,slot:string} */
    public function occurrence(array $s, string $date): array
    {
        $utc = new \DateTimeZone('UTC');
        $start = $this->london->resolveLocal($date, (string) $s['start_local'])->setTimezone($utc);
        $cutoff = $this->london->resolveLocal($date, (string) $s['cutoff_local'])->setTimezone($utc);
        $ready = $this->london->resolveLocal($date, (string) $s['ready_local'])->setTimezone($utc);
        if ($ready < $start) {
            $ready = $start;
        }
        return ['date' => $date, 'start' => $start, 'cutoff' => $cutoff, 'ready' => $ready, 'slot' => $date . 'T' . $s['cutoff_local']];
    }

    public static function describe(array $s): string
    {
        if ($s['repeat_kind'] === 'once') {
            return 'Once on ' . (new \DateTimeImmutable($s['one_off_date'] . ' 12:00:00'))->format('D j M Y');
        }
        $days = array_values(array_intersect(array_keys(self::DAYS), explode(',', (string) $s['weekdays'])));
        if (count($days) === 7) {
            return 'Every day';
        }
        $names = array_map(static fn (string $d): string => self::DAYS[$d], $days);
        $last = array_pop($names);
        return 'Every ' . ($names === [] ? $last : implode(', ', $names) . ' and ' . $last);
    }

    /** Whether two schedules can be in production on the same day at the same time. */
    public static function overlap(array $a, array $b): bool
    {
        $sameDay = match (true) {
            $a['repeat_kind'] === 'once' => self::occursOn($b, (string) $a['one_off_date']),
            $b['repeat_kind'] === 'once' => self::occursOn($a, (string) $b['one_off_date']),
            default => array_intersect(explode(',', (string) $a['weekdays']), explode(',', (string) $b['weekdays'])) !== [],
        };
        if (!$sameDay) {
            return false;
        }
        if ($a['cutoff_local'] === $b['cutoff_local'] || $a['start_local'] === $b['start_local']) {
            return true;
        }
        return $a['start_local'] < $b['ready_local'] && $b['start_local'] < $a['ready_local'];
    }
}
