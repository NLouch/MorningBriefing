<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Pipeline\RunState;
use MorningBrief\Domain\Pipeline\Stages;
use MorningBrief\Domain\Schedule\LondonSchedule;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Uuid;

final class SchedulerService
{
    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly LondonSchedule $london = new LondonSchedule(),
        private readonly string $feedMode = FeedMode::FIXTURE,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function tick(): array
    {
        $schedule = $this->settings->schedule();
        if ($schedule === null || !(int) $schedule['enabled']) {
            return [];
        }
        $programme = $this->settings->get('schedule') ?? [];
        if (!empty($programme['paused'])) {
            return [];
        }
        $nowLocal = $this->clock->nowIn((string) $schedule['timezone']);
        $localDate = $nowLocal->format('Y-m-d');
        $start = $this->london->resolveLocal($localDate, (string) $schedule['start_local'], (string) $schedule['timezone']);
        if (!$this->london->isDue($this->clock->nowUtc(), $start->setTimezone(new \DateTimeZone('UTC')))) {
            return [];
        }
        $created = $this->enqueueStandard((int) $schedule['id'], $localDate, $schedule);
        return $created ? [$created] : [];
    }

    /**
     * Create today's edition even before the start time.
     * If today's standard edition already exists, create one separate early edition.
     *
     * @return list<array<string, mixed>>
     */
    public function tickIgnoringTime(): array
    {
        $schedule = $this->settings->schedule();
        if ($schedule === null || !(int) $schedule['enabled']) {
            return [];
        }
        $programme = $this->settings->get('schedule') ?? [];
        if (!empty($programme['paused'])) {
            return [];
        }
        $nowLocal = $this->clock->nowIn((string) $schedule['timezone']);
        $localDate = $nowLocal->format('Y-m-d');
        $created = $this->enqueueStandard((int) $schedule['id'], $localDate, $schedule, 'run');
        if ($created !== null) {
            return [$created];
        }
        $early = $this->enqueueEarly((int) $schedule['id'], $localDate, $schedule);
        return $early ? [$early] : [];
    }

    /**
     * Create a review run for the owner. If today's standard edition already exists,
     * create a separate review edition instead of doing nothing.
     *
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    public function enqueueManualReview(int $scheduleId, string $localDate, array $schedule): array
    {
        $standard = $this->enqueueStandard($scheduleId, $localDate, $schedule, 'review');
        if ($standard !== null) {
            return $standard;
        }
        return $this->enqueueReviewEdition($scheduleId, $localDate, $schedule);
    }

    /**
     * Queues a separate live-feed review run. Before the day's cutoff, the cutoff of this run
     * is the moment it was queued, so its lookback window covers news that has already happened.
     *
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    public function enqueueLiveFeeds(int $scheduleId, string $localDate, array $schedule): array
    {
        $pdo = $this->db->pdo();
        $key = $this->london->instanceKey($scheduleId, $localDate, 'special', FeedMode::LIVE_FEEDS . '-' . str_replace('-', '', Uuid::v4()));
        $pdo->beginTransaction();
        try {
            $tz = (string) $schedule['timezone'];
            $utc = new \DateTimeZone('UTC');
            $queued = $this->clock->nowUtc()->setTimezone($utc);
            $cutoff = $this->london->resolveLocal($localDate, (string) $schedule['cutoff_local'], $tz)->setTimezone($utc);
            $early = $queued < $cutoff;
            if ($early) {
                $cutoff = $queued;
            }
            $target = $this->london->resolveLocal($localDate, (string) $schedule['target_local'], $tz)->setTimezone($utc);
            if ($target < $queued) {
                $target = $queued;
            }
            $now = $this->db->now();
            $ins = $pdo->prepare('INSERT INTO editions (schedule_id, local_date, timezone, edition_type, instance_key, scheduled_at, target_at, cutoff_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $ins->execute([
                $scheduleId, $localDate, $tz, FeedMode::LIVE_FEEDS, $key,
                $queued->format('Y-m-d H:i:s.u'), $target->format('Y-m-d H:i:s.u'), $cutoff->format('Y-m-d H:i:s.u'), $now,
            ]);
            $editionId = (int) $pdo->lastInsertId();
            $runPublic = Uuid::v4();
            $run = $pdo->prepare('INSERT INTO runs (public_id, edition_id, settings_version_id, state, deadline_at, current_stage, created_at, mode, feed_mode) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $run->execute([$runPublic, $editionId, $this->settings->latestVersionId(), RunState::QUEUED, $target->format('Y-m-d H:i:s.u'), Stages::ORDER[0], $now, 'review', FeedMode::LIVE_FEEDS]);
            $runId = (int) $pdo->lastInsertId();
            $stage = $pdo->prepare('INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state) VALUES (?, ?, ?, 1, ?)');
            $stage->execute([$runId, 'plan', 'edition', 'pending']);
            $pdo->commit();
            return ['edition_id' => $editionId, 'run_id' => $runId, 'public_id' => $runPublic, 'instance_key' => $key, 'early' => $early];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>|null
     */
    public function enqueueStandard(int $scheduleId, string $localDate, array $schedule, string $mode = 'run'): ?array
    {
        $pdo = $this->db->pdo();
        $key = $this->london->instanceKey($scheduleId, $localDate, 'standard');
        $pdo->beginTransaction();
        try {
            $existing = $pdo->prepare('SELECT id FROM editions WHERE instance_key = ?');
            $existing->execute([$key]);
            if ($existing->fetchColumn()) {
                $pdo->commit();
                return null;
            }
            $tz = (string) $schedule['timezone'];
            $start = $this->london->resolveLocal($localDate, (string) $schedule['start_local'], $tz)->setTimezone(new \DateTimeZone('UTC'));
            $target = $this->london->resolveLocal($localDate, (string) $schedule['target_local'], $tz)->setTimezone(new \DateTimeZone('UTC'));
            $cutoff = $this->london->resolveLocal($localDate, (string) $schedule['cutoff_local'], $tz)->setTimezone(new \DateTimeZone('UTC'));
            $now = $this->db->now();
            $ins = $pdo->prepare('INSERT INTO editions (schedule_id, local_date, timezone, edition_type, instance_key, scheduled_at, target_at, cutoff_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $ins->execute([
                $scheduleId, $localDate, $tz, 'standard', $key,
                $start->format('Y-m-d H:i:s.u'), $target->format('Y-m-d H:i:s.u'), $cutoff->format('Y-m-d H:i:s.u'), $now,
            ]);
            $editionId = (int) $pdo->lastInsertId();
            $runPublic = Uuid::v4();
            $run = $pdo->prepare('INSERT INTO runs (public_id, edition_id, settings_version_id, state, deadline_at, current_stage, created_at, mode, feed_mode) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $run->execute([$runPublic, $editionId, $this->settings->latestVersionId(), RunState::QUEUED, $target->format('Y-m-d H:i:s.u'), Stages::ORDER[0], $now, $mode, $this->feedMode]);
            $runId = (int) $pdo->lastInsertId();
            $stage = $pdo->prepare('INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state) VALUES (?, ?, ?, 1, ?)');
            $stage->execute([$runId, 'plan', 'edition', 'pending']);
            $pdo->commit();
            return ['edition_id' => $editionId, 'run_id' => $runId, 'public_id' => $runPublic, 'instance_key' => $key];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    private function enqueueReviewEdition(int $scheduleId, string $localDate, array $schedule): array
    {
        $pdo = $this->db->pdo();
        $key = $this->london->instanceKey($scheduleId, $localDate, 'special', 'review-' . str_replace('-', '', Uuid::v4()));
        $pdo->beginTransaction();
        try {
            $tz = (string) $schedule['timezone'];
            $start = $this->london->resolveLocal($localDate, (string) $schedule['start_local'], $tz)->setTimezone(new \DateTimeZone('UTC'));
            $target = $this->london->resolveLocal($localDate, (string) $schedule['target_local'], $tz)->setTimezone(new \DateTimeZone('UTC'));
            $cutoff = $this->london->resolveLocal($localDate, (string) $schedule['cutoff_local'], $tz)->setTimezone(new \DateTimeZone('UTC'));
            $now = $this->db->now();
            $ins = $pdo->prepare('INSERT INTO editions (schedule_id, local_date, timezone, edition_type, instance_key, scheduled_at, target_at, cutoff_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $ins->execute([
                $scheduleId, $localDate, $tz, 'special', $key,
                $start->format('Y-m-d H:i:s.u'), $target->format('Y-m-d H:i:s.u'), $cutoff->format('Y-m-d H:i:s.u'), $now,
            ]);
            $editionId = (int) $pdo->lastInsertId();
            $runPublic = Uuid::v4();
            $run = $pdo->prepare('INSERT INTO runs (public_id, edition_id, settings_version_id, state, deadline_at, current_stage, created_at, mode, feed_mode) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $run->execute([$runPublic, $editionId, $this->settings->latestVersionId(), RunState::QUEUED, $target->format('Y-m-d H:i:s.u'), Stages::ORDER[0], $now, 'review', $this->feedMode]);
            $runId = (int) $pdo->lastInsertId();
            $stage = $pdo->prepare('INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state) VALUES (?, ?, ?, 1, ?)');
            $stage->execute([$runId, 'plan', 'edition', 'pending']);
            $pdo->commit();
            return ['edition_id' => $editionId, 'run_id' => $runId, 'public_id' => $runPublic, 'instance_key' => $key];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>|null
     */
    private function enqueueEarly(int $scheduleId, string $localDate, array $schedule): ?array
    {
        $pdo = $this->db->pdo();
        $key = $this->london->instanceKey($scheduleId, $localDate, 'special', 'ignore-time');
        $pdo->beginTransaction();
        try {
            $existing = $pdo->prepare('SELECT id FROM editions WHERE instance_key = ?');
            $existing->execute([$key]);
            if ($existing->fetchColumn()) {
                $pdo->commit();
                return null;
            }
            $tz = (string) $schedule['timezone'];
            $start = $this->london->resolveLocal($localDate, (string) $schedule['start_local'], $tz)->setTimezone(new \DateTimeZone('UTC'));
            $target = $this->london->resolveLocal($localDate, (string) $schedule['target_local'], $tz)->setTimezone(new \DateTimeZone('UTC'));
            $cutoff = $this->london->resolveLocal($localDate, (string) $schedule['cutoff_local'], $tz)->setTimezone(new \DateTimeZone('UTC'));
            $now = $this->db->now();
            $ins = $pdo->prepare('INSERT INTO editions (schedule_id, local_date, timezone, edition_type, instance_key, scheduled_at, target_at, cutoff_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $ins->execute([
                $scheduleId, $localDate, $tz, 'special', $key,
                $start->format('Y-m-d H:i:s.u'), $target->format('Y-m-d H:i:s.u'), $cutoff->format('Y-m-d H:i:s.u'), $now,
            ]);
            $editionId = (int) $pdo->lastInsertId();
            $runPublic = Uuid::v4();
            $run = $pdo->prepare('INSERT INTO runs (public_id, edition_id, settings_version_id, state, deadline_at, current_stage, created_at, mode, feed_mode) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $run->execute([$runPublic, $editionId, $this->settings->latestVersionId(), RunState::QUEUED, $target->format('Y-m-d H:i:s.u'), Stages::ORDER[0], $now, 'review', $this->feedMode]);
            $runId = (int) $pdo->lastInsertId();
            $stage = $pdo->prepare('INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state) VALUES (?, ?, ?, 1, ?)');
            $stage->execute([$runId, 'plan', 'edition', 'pending']);
            $pdo->commit();
            return ['edition_id' => $editionId, 'run_id' => $runId, 'public_id' => $runPublic, 'instance_key' => $key];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
