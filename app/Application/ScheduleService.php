<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Schedule\Recurrence;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;

/** The owner's list of scheduled runs, blackout dates and cron state. */
final class ScheduleService
{
    public const MAX_SCHEDULES = 20;
    public const MAX_HOURS_BACK = 168;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly Recurrence $recurrence = new Recurrence(),
    ) {
    }

    /** Copies the single daily schedule into the list once. */
    public function migrate(): void
    {
        if ($this->state('migrated') !== null) {
            return;
        }
        $old = $this->settings->schedule();
        if ($old === null) {
            return;
        }
        $pdo = $this->db->pdo();
        $claim = $pdo->prepare("INSERT IGNORE INTO cron_state (`key`, value_json, updated_at) VALUES ('migrated', '{\"done\":true}', ?)");
        $claim->execute([$this->db->now()]);
        if ($claim->rowCount() !== 1 || (int) $pdo->query('SELECT COUNT(*) FROM scheduled_runs')->fetchColumn() > 0) {
            return;
        }
        $rules = (array) $this->settings->get('schedule');
        $days = array_values(array_intersect(array_keys(Recurrence::DAYS), (array) ($rules['days'] ?? [])));
        $start = (string) $old['start_local'];
        $ready = max($start, (string) $old['target_local']);
        $cutoff = min((string) $old['cutoff_local'], $ready);
        $lookback = (array) $this->settings->get('lookback');
        $now = $this->db->now();
        $pdo->prepare("INSERT INTO scheduled_runs (name, enabled, repeat_kind, weekdays, hours_back, start_local, cutoff_local, ready_local, created_at, updated_at) VALUES (?, ?, 'weekly', ?, ?, ?, ?, ?, ?, ?)")
            ->execute([(string) $old['name'], (int) $old['enabled'], implode(',', $days === [] ? array_keys(Recurrence::DAYS) : $days),
                max(1, min(self::MAX_HOURS_BACK, (int) ($lookback['first_run_hours'] ?? 24))), $start, $cutoff, $ready, $now, $now]);
    }

    public function state(string $key): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT value_json FROM cron_state WHERE `key` = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (json_decode((string) $v, true) ?: []);
    }

    public function setState(string $key, array $value): void
    {
        $this->db->pdo()->prepare('INSERT INTO cron_state (`key`, value_json, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), updated_at = VALUES(updated_at)')
            ->execute([$key, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $this->now()]);
    }

    public function now(): string
    {
        return $this->clock->nowUtc()->format('Y-m-d H:i:s.u');
    }

    public function all(): array
    {
        return $this->db->pdo()->query('SELECT * FROM scheduled_runs ORDER BY start_local, id')->fetchAll();
    }

    public function find(int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM scheduled_runs WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function save(array $in, ?int $id = null): int
    {
        $existing = $id === null ? null : ($this->find($id) ?? throw new \InvalidArgumentException('That scheduled run no longer exists.'));
        if ($existing === null && count($this->all()) >= self::MAX_SCHEDULES) {
            throw new \InvalidArgumentException('You can keep up to ' . self::MAX_SCHEDULES . ' scheduled runs.');
        }
        $str = static fn (string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
        $name = (string) preg_replace('/\s+/u', ' ', $str('name'));
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1f<>]/', $name) === 1) {
            throw new \InvalidArgumentException('Give the scheduled run a plain-text name of up to 80 characters.');
        }
        $kind = $str('repeat_kind') === 'once' ? 'once' : 'weekly';
        $days = [];
        $date = null;
        if ($kind === 'weekly') {
            $picked = is_array($in['weekdays'] ?? null) ? array_filter($in['weekdays'], 'is_string') : [];
            $days = array_values(array_intersect(array_keys(Recurrence::DAYS), $picked));
            if ($days === []) {
                throw new \InvalidArgumentException('Choose at least one weekday.');
            }
        } else {
            $date = self::date($str('one_off_date'));
            if ($date < $this->clock->nowIn(Recurrence::TIMEZONE)->format('Y-m-d')) {
                throw new \InvalidArgumentException('Choose a one-off date that has not passed.');
            }
        }
        $hours = self::int($str('hours_back'), 'Hours back', 1, self::MAX_HOURS_BACK);
        $times = [];
        foreach (['start_local' => 'Start', 'cutoff_local' => 'Cutoff', 'ready_local' => 'Ready-by'] as $k => $label) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $str($k)) !== 1) {
                throw new \InvalidArgumentException($label . ' must be a 24-hour time such as 04:30.');
            }
            $times[$k] = $str($k);
        }
        if ($times['ready_local'] <= $times['start_local']) {
            throw new \InvalidArgumentException('Ready-by must be later than the start time on the same day.');
        }
        if ($times['cutoff_local'] >= $times['ready_local']) {
            throw new \InvalidArgumentException('Cutoff must be earlier than the ready-by time.');
        }
        $minutes = $str('episode_minutes') === '' ? null : self::int($str('episode_minutes'), 'Episode length', 3, 40);
        $row = ['name' => $name, 'repeat_kind' => $kind, 'weekdays' => implode(',', $days), 'one_off_date' => $date, 'hours_back' => $hours,
            'episode_minutes' => $minutes, 'enabled' => $existing === null ? 1 : (int) $existing['enabled']] + $times;
        $this->assertNoOverlap($row, $id);
        $now = $this->db->now();
        $values = [$name, $kind, $row['weekdays'], $date, $hours, $times['start_local'], $times['cutoff_local'], $times['ready_local'], $minutes, $this->now(), $now];
        $pdo = $this->db->pdo();
        if ($existing === null) {
            $pdo->prepare('INSERT INTO scheduled_runs (name, repeat_kind, weekdays, one_off_date, hours_back, start_local, cutoff_local, ready_local, episode_minutes, active_from, updated_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([...$values, $now]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE scheduled_runs SET name = ?, repeat_kind = ?, weekdays = ?, one_off_date = ?, hours_back = ?, start_local = ?, cutoff_local = ?, ready_local = ?, episode_minutes = ?, active_from = ?, updated_at = ?, version = version + 1 WHERE id = ?')
                ->execute([...$values, $id]);
        }
        $this->syncAnchor();
        return $id;
    }

    private function assertNoOverlap(array $row, ?int $id): void
    {
        if ((int) $row['enabled'] !== 1) {
            return;
        }
        $today = $this->clock->nowIn(Recurrence::TIMEZONE)->format('Y-m-d');
        foreach ($this->all() as $other) {
            if ((int) $other['id'] === $id || (int) $other['enabled'] !== 1 || ($other['repeat_kind'] === 'once' && $other['one_off_date'] < $today)) {
                continue;
            }
            if (Recurrence::overlap($row, $other)) {
                throw new \InvalidArgumentException('This overlaps "' . $other['name'] . '" on the same day. Give each scheduled run its own time between start and ready-by.');
            }
        }
    }

    public function toggle(int $id, bool $on): void
    {
        $row = $this->find($id) ?? throw new \InvalidArgumentException('That scheduled run no longer exists.');
        if ($on) {
            $this->assertNoOverlap(['enabled' => 1] + $row, $id);
        }
        $this->db->pdo()->prepare('UPDATE scheduled_runs SET enabled = ?, active_from = ?, updated_at = ?, version = version + 1 WHERE id = ?')
            ->execute([$on ? 1 : 0, $this->now(), $this->db->now(), $id]);
        $this->syncAnchor();
    }

    public function delete(int $id): void
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM scheduled_runs WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() !== 1) {
            throw new \InvalidArgumentException('That scheduled run no longer exists.');
        }
        $this->syncAnchor();
    }

    /** Keeps the times used by manual runs in step with the first scheduled run. */
    private function syncAnchor(): void
    {
        $anchor = $this->settings->schedule();
        $first = $this->db->pdo()->query('SELECT * FROM scheduled_runs WHERE enabled = 1 ORDER BY id LIMIT 1')->fetch();
        if ($anchor === null || $first === false) {
            return;
        }
        $this->db->pdo()->prepare('UPDATE schedules SET start_local = ?, cutoff_local = ?, target_local = ?, updated_at = ? WHERE id = ?')
            ->execute([$first['start_local'], $first['cutoff_local'], $first['ready_local'], $this->db->now(), $anchor['id']]);
    }

    public function paused(): bool
    {
        return !empty(((array) $this->settings->get('schedule'))['paused']);
    }

    public function latePolicy(): string
    {
        return ($this->settings->schedule()['late_policy'] ?? '') === 'hold' ? 'hold' : 'publish_late_labelled';
    }

    public function setGlobal(bool $paused, string $late, int $userId): void
    {
        $anchor = $this->settings->schedule();
        if ($anchor === null) {
            return;
        }
        $wasPaused = $this->paused();
        $this->settings->updateSchedule([
            'start_local' => $anchor['start_local'], 'cutoff_local' => $anchor['cutoff_local'], 'target_local' => $anchor['target_local'],
            'late_policy' => $late === 'hold' ? 'hold' : 'publish_late_labelled', 'paused' => $paused,
        ], $userId);
        if ($wasPaused && !$paused) {
            $this->setState('resumed', ['at' => $this->now()]);
        }
    }

    public function blackouts(): array
    {
        return $this->db->pdo()->query('SELECT * FROM schedule_blackouts ORDER BY local_date')->fetchAll();
    }

    public function addBlackout(string $from, string $to, string $note): int
    {
        $from = self::date(trim($from));
        $to = trim($to) === '' ? $from : self::date(trim($to));
        if ($to < $from) {
            throw new \InvalidArgumentException('The last blackout date must be on or after the first.');
        }
        $note = mb_substr(trim((string) preg_replace('/[\x00-\x1f<>]/', '', $note)), 0, 120);
        $a = new \DateTimeImmutable($from, new \DateTimeZone('UTC'));
        $b = new \DateTimeImmutable($to, new \DateTimeZone('UTC'));
        if ($a->diff($b)->days > 60) {
            throw new \InvalidArgumentException('Add at most 60 blackout days at a time.');
        }
        $stmt = $this->db->pdo()->prepare('INSERT IGNORE INTO schedule_blackouts (local_date, note, created_at) VALUES (?, ?, ?)');
        $n = 0;
        for ($d = $a; $d <= $b; $d = $d->modify('+1 day')) {
            $stmt->execute([$d->format('Y-m-d'), $note, $this->db->now()]);
            $n += $stmt->rowCount();
        }
        return $n;
    }

    public function removeBlackout(int $id): void
    {
        $this->db->pdo()->prepare('DELETE FROM schedule_blackouts WHERE id = ?')->execute([$id]);
    }

    /** @return array<string,true> */
    public function blackoutSet(): array
    {
        return array_fill_keys(array_column($this->blackouts(), 'local_date'), true);
    }

    /** Upcoming occurrences that have not been created yet. */
    public function upcoming(int $limit = 8): array
    {
        $schedules = array_values(array_filter($this->all(), static fn (array $s): bool => (int) $s['enabled'] === 1));
        if ($schedules === []) {
            return [];
        }
        $now = $this->clock->nowUtc();
        $today = $this->clock->nowIn(Recurrence::TIMEZONE)->format('Y-m-d');
        $blackouts = $this->blackoutSet();
        $taken = $this->db->pdo()->prepare('SELECT scheduled_run_id, local_date FROM automatic_runs WHERE local_date >= ?');
        $taken->execute([$today]);
        $done = [];
        foreach ($taken->fetchAll() as $t) {
            $done[$t['scheduled_run_id'] . ':' . $t['local_date']] = true;
        }
        $dates = [];
        $cursor = new \DateTimeImmutable($today, new \DateTimeZone('UTC'));
        for ($i = 0; $i < 70; $i++) {
            $dates[$cursor->modify('+' . $i . ' days')->format('Y-m-d')] = true;
        }
        foreach ($schedules as $s) {
            if ($s['repeat_kind'] === 'once' && $s['one_off_date'] >= $today) {
                $dates[$s['one_off_date']] = true;
            }
        }
        ksort($dates);
        $out = [];
        foreach (array_keys($dates) as $date) {
            $day = [];
            foreach ($schedules as $s) {
                if (!Recurrence::occursOn($s, $date) || isset($done[$s['id'] . ':' . $date])) {
                    continue;
                }
                $o = $this->recurrence->occurrence($s, $date);
                if ($o['start'] <= $now) {
                    continue;
                }
                $day[] = $o + ['schedule' => $s, 'blackout' => isset($blackouts[$date])];
            }
            usort($day, static fn (array $x, array $y): int => $x['start'] <=> $y['start']);
            array_push($out, ...$day);
            if (count($out) >= $limit) {
                break;
            }
        }
        return array_slice($out, 0, $limit);
    }

    public function occurrence(array $s, string $date): array
    {
        return $this->recurrence->occurrence($s, $date);
    }

    /** The automatic occurrence behind a run, if any. */
    public static function automaticFor(Database $db, int $runId): ?array
    {
        $stmt = $db->pdo()->prepare('SELECT * FROM automatic_runs WHERE run_id = ?');
        $stmt->execute([$runId]);
        return $stmt->fetch() ?: null;
    }

    public static function local(string|\DateTimeImmutable $at, string $format = 'D j M H:i'): string
    {
        $d = is_string($at) ? new \DateTimeImmutable($at, new \DateTimeZone('UTC')) : $at;
        return $d->setTimezone(new \DateTimeZone(Recurrence::TIMEZONE))->format($format);
    }

    private static function date(string $raw): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if ($d === false || $d->format('Y-m-d') !== $raw) {
            throw new \InvalidArgumentException('Choose a valid date.');
        }
        return $raw;
    }

    private static function int(string $raw, string $label, int $min, int $max): int
    {
        if (preg_match('/^\d{1,4}$/', $raw) !== 1 || (int) $raw < $min || (int) $raw > $max) {
            throw new \InvalidArgumentException($label . ' must be a whole number from ' . $min . ' to ' . $max . '.');
        }
        return (int) $raw;
    }
}
