<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Artwork\EpisodeCover;
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Pipeline\RunState;
use MorningBrief\Domain\Schedule\Recurrence;
use MorningBrief\Domain\Setup\Providers;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Logger;
use MorningBrief\Infrastructure\Uuid;

/**
 * The cron tick: starts due scheduled runs and carries them through the existing live services.
 */
final class AutomationService
{
    public const TICK_SECONDS = 90;
    /** No step is started that could run past this many seconds into a tick. */
    public const CEILING_SECONDS = 300;
    public const COLLECT_MINUTES = 30;
    private const LATE_START_HOURS = 3;
    private const MAX_RUN_HOURS = 8;

    public const LABELS = [
        'active' => 'In progress', 'published' => 'Published', 'held' => 'Held for review', 'failed' => 'Failed',
        'budget' => 'Stopped by budget', 'quiet' => 'Quiet day', 'cancelled' => 'Cancelled', 'missed' => 'Missed',
    ];
    public const STAGES = ['ingest' => 'Collecting and selecting stories', 'filter' => 'Filtering deals and adverts', 'draft' => 'Research and script', 'audio' => 'Voicing audio', 'finish' => 'Mastering, cover art and checks', 'publish' => 'Publishing', 'done' => 'Finished'];

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly SetupService $setup,
        private readonly ScheduleService $schedules,
        private readonly PaidCallGate $gate,
        private readonly WorkerService $worker,
        private readonly IngestService $ingest,
        private readonly LiveDraftService $drafts,
        private readonly LiveAudioService $audio,
        private readonly FinishService $finish,
        private readonly EpisodeService $episodes,
        private readonly NotificationService $notifications,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly Logger $logger,
        private readonly string $appKey,
        private readonly ?DealFilterService $deals = null,
    ) {
    }

    public function config(): array
    {
        return (array) $this->settings->get('automation') + ['enabled' => false, 'publish' => 'review', 'art' => 'generate', 'owner_id' => null, 'enabled_at' => null, 'limits' => null];
    }

    public function enabled(): bool
    {
        $c = $this->config();
        return $c['enabled'] === true && is_int($c['owner_id']);
    }

    /** What the owner confirms before automatic runs are switched on. */
    public function readiness(): array
    {
        $c = $this->config();
        $budgets = $this->setup->budgets();
        $problems = [];
        foreach (['monthly' => 'monthly', 'run' => 'per-run'] as $scope => $label) {
            if ($budgets[$scope]['limit'] === null) {
                $problems[] = 'Set a ' . $label . ' spending limit.';
            }
        }
        $roles = ['research', 'script', 'tts', 'cloudconvert'];
        if ($c['art'] === 'generate') {
            $roles[] = 'image';
            if (!EpisodeCover::available()) {
                $problems[] = 'This server cannot composite generated cover art. Choose the branded fallback cover.';
            }
        }
        foreach ($roles as $role) {
            $missing = $this->setup->missing($role);
            if ($missing !== []) {
                $problems[] = Providers::ROLES[$role]['label'] . ' needs: ' . implode(', ', $missing) . '.';
            }
        }
        $feeds = array_filter($this->settings->sources(), static fn (array $s): bool => (int) $s['enabled'] === 1 && !FeedMode::isFixtureHost((string) $s['normalized_url']));
        if ($feeds === []) {
            $problems[] = 'Enable at least one real news feed.';
        }
        if (array_filter($this->settings->topics(), static fn (array $t): bool => (int) $t['enabled'] === 1) === []) {
            $problems[] = 'Enable at least one topic.';
        }
        if (array_filter($this->schedules->all(), static fn (array $s): bool => (int) $s['enabled'] === 1) === []) {
            $problems[] = 'Switch on at least one scheduled run.';
        }
        $limits = ['monthly' => $budgets['monthly']['limit'], 'run' => $budgets['run']['limit']];
        $spend = $this->gate->spend();
        return [
            'allowed' => $problems === [], 'problems' => $problems, 'limits' => $limits, 'warning_pct' => $budgets['monthly']['warning_pct'],
            'spent' => $spend['committed'] + $spend['reserved'],
            'token' => hash_hmac('sha256', 'automation|' . json_encode([$limits, $c['publish'], $c['art']]), $this->appKey),
        ];
    }

    public function enable(int $userId, string $token): void
    {
        $r = $this->readiness();
        if (!$r['allowed']) {
            throw new \InvalidArgumentException(implode(' ', $r['problems']));
        }
        if (!hash_equals($r['token'], $token)) {
            throw new \InvalidArgumentException('The budget limits or options changed. Review them and confirm again.');
        }
        $c = $this->config();
        $this->settings->put('automation', ['enabled' => true, 'owner_id' => $userId, 'enabled_at' => $this->now(), 'limits' => $r['limits']] + $c, $userId);
        $this->audit->record($userId, 'automation.enable', 'automation', null, ['limits' => $r['limits'], 'publish' => $c['publish'], 'art' => $c['art']]);
    }

    public function disable(int $userId): void
    {
        $this->settings->put('automation', ['enabled' => false] + $this->config(), $userId);
        $this->audit->record($userId, 'automation.disable', 'automation');
    }

    public function saveOptions(string $publish, string $art, int $userId): void
    {
        $publish = $publish === 'auto' ? 'auto' : 'review';
        $art = $art === 'fallback' ? 'fallback' : 'generate';
        $this->settings->put('automation', ['publish' => $publish, 'art' => $art] + $this->config(), $userId);
        $this->audit->record($userId, 'automation.options', 'automation', null, ['publish' => $publish, 'art' => $art]);
    }

    /** True when a budget was raised above what the owner confirmed. */
    public function limitsRaised(): bool
    {
        $c = $this->config();
        if (!is_array($c['limits'])) {
            return false;
        }
        $b = $this->setup->budgets();
        foreach (['monthly', 'run'] as $scope) {
            if ($b[$scope]['limit'] !== null && $b[$scope]['limit'] > (int) ($c['limits'][$scope] ?? 0)) {
                return true;
            }
        }
        return false;
    }

    /** One cron tick. */
    public function tick(int $seconds = self::TICK_SECONDS, bool $wait = true): array
    {
        $pdo = $this->db->pdo();
        $lock = 'mb_cron_' . substr(hash('sha256', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 16);
        if ((int) $pdo->query("SELECT GET_LOCK('{$lock}', 0)")->fetchColumn() !== 1) {
            return ['skipped' => 'Another cron tick is still running.'];
        }
        $began = microtime(true);
        $seconds = max(1, min(120, $seconds));
        $out = ['started' => 0, 'steps' => 0, 'collected' => null, 'emails' => 0];
        $this->schedules->setState('heartbeat', ['at' => $this->now(), 'status' => 'running', 'php' => PHP_VERSION]);
        $status = 'ok';
        try {
            $this->settleCancelled();
            if ($this->enabled()) {
                $out['started'] = $this->startDue();
                $out['steps'] = $this->work($began, $seconds, $wait);
                if ($this->enabled() && microtime(true) - $began < self::CEILING_SECONDS - 60) {
                    $out['collected'] = $this->collect();
                }
            }
            $this->settleCancelled();
            $out['emails'] = $this->notifications->deliver();
        } catch (\Throwable $e) {
            $status = 'error';
            $this->logger->log('error', 'cron_failed', ['type' => $e::class, 'line' => $e->getLine(), 'file' => basename($e->getFile())]);
        } finally {
            if (PHP_SAPI === 'cli') {
                @set_time_limit(0);
            }
            $this->schedules->setState('heartbeat', ['at' => $this->now(), 'status' => $status, 'php' => PHP_VERSION, 'seconds' => round(microtime(true) - $began, 1), 'result' => $out]);
            $pdo->query("SELECT RELEASE_LOCK('{$lock}')");
        }
        return $out + ['status' => $status];
    }

    public function heartbeat(): array
    {
        $h = $this->schedules->state('heartbeat');
        if ($h === null) {
            return ['ok' => false, 'detail' => 'Cron has not run yet.', 'at' => null];
        }
        $age = $this->clock->nowUtc()->getTimestamp() - self::ts($h['at']);
        $when = ScheduleService::local($h['at'], 'D j M H:i');
        $ago = $age < 90 ? 'just now' : ($age < 7200 ? intdiv($age, 60) . ' minutes ago' : intdiv($age, 3600) . ' hours ago');
        $stale = $age > 900;
        $detail = 'Last cron tick ' . $when . ' UK time (' . $ago . ')';
        if ($h['status'] === 'error') {
            $detail .= ', which ended with an error';
        } elseif ($h['status'] === 'running') {
            $detail .= $stale ? ', which did not finish' : ', still running';
        }
        return ['ok' => !$stale && $h['status'] !== 'error', 'detail' => $detail . '.', 'at' => $h['at']];
    }

    public static function cronCommand(string $root): string
    {
        $php = '/opt/alt/php83/usr/bin/php';
        return $php . ' ' . rtrim($root, '/') . '/bin/cron.php';
    }

    private function startDue(): int
    {
        if ($this->schedules->paused() || $this->limitsRaised()) {
            return 0;
        }
        $c = $this->config();
        $now = $this->clock->nowUtc();
        $today = $this->clock->nowIn(Recurrence::TIMEZONE)->format('Y-m-d');
        $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $blackouts = $this->schedules->blackoutSet();
        $floor = max(self::ts((string) $c['enabled_at']), self::ts((string) ($this->schedules->state('resumed')['at'] ?? '1970-01-01')));
        $due = [];
        foreach ($this->schedules->all() as $s) {
            if ((int) $s['enabled'] !== 1) {
                continue;
            }
            foreach ([$yesterday, $today] as $date) {
                if (!Recurrence::occursOn($s, $date) || isset($blackouts[$date])) {
                    continue;
                }
                $o = $this->schedules->occurrence($s, $date);
                $from = max($floor, $s['active_from'] === null ? 0 : self::ts((string) $s['active_from']));
                if ($o['start'] > $now || $o['start']->getTimestamp() < $from) {
                    continue;
                }
                $due[] = $o + ['schedule' => $s];
            }
        }
        usort($due, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $started = 0;
        foreach ($due as $o) {
            if ($this->create($o, (int) $c['owner_id'])) {
                $started++;
            }
        }
        return $started;
    }

    private function create(array $o, int $owner): bool
    {
        $pdo = $this->db->pdo();
        $s = $o['schedule'];
        $now = $this->clock->nowUtc();
        $anchor = $this->settings->schedule();
        if ($anchor === null) {
            return false;
        }
        $f = static fn (\DateTimeImmutable $d): string => $d->format('Y-m-d H:i:s.u');
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM schedules WHERE id = ? FOR UPDATE')->execute([$anchor['id']]);
            $seen = $pdo->prepare('SELECT id FROM automatic_runs WHERE (scheduled_run_id = ? AND local_date = ?) OR slot_key = ?');
            $seen->execute([$s['id'], $o['date'], $o['slot']]);
            if ($seen->fetchColumn() !== false) {
                $pdo->commit();
                return false;
            }
            $lateStart = $this->schedules->latePolicy() === 'hold' ? $o['ready'] : $o['ready']->modify('+' . self::LATE_START_HOURS . ' hours');
            $missed = $now > $lateStart;
            $busy = (int) $pdo->query("SELECT COUNT(*) FROM automatic_runs WHERE state = 'active'")->fetchColumn() > 0;
            if ($busy && !$missed) {
                $pdo->commit();
                return false;
            }
            $at = $this->now();
            $runId = null;
            $public = null;
            if (!$missed) {
                $key = 'auto:' . $s['id'] . ':' . $o['date'];
                $pdo->prepare('INSERT INTO editions (schedule_id, local_date, timezone, edition_type, instance_key, scheduled_at, target_at, cutoff_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$anchor['id'], $o['date'], Recurrence::TIMEZONE, 'scheduled', $key, $f($o['start']), $f($o['ready']), $f($o['cutoff']), $this->db->now()]);
                $edition = (int) $pdo->lastInsertId();
                $public = Uuid::v4();
                $pdo->prepare('INSERT INTO runs (public_id, edition_id, settings_version_id, state, deadline_at, current_stage, created_by, created_at, mode, feed_mode) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$public, $edition, $this->settings->latestVersionId(), RunState::QUEUED, $f($o['ready']), 'plan', $owner, $this->db->now(), 'automatic', FeedMode::LIVE_FEEDS]);
                $runId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state) VALUES (?, 'plan', 'edition', 1, 'pending')")->execute([$runId]);
            }
            $pdo->prepare('INSERT INTO automatic_runs (scheduled_run_id, name, local_date, slot_key, run_id, state, stage, hours_back, episode_minutes, start_at, cutoff_at, ready_at, owner_id, summary, created_at, updated_at, finished_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$s['id'], $s['name'], $o['date'], $o['slot'], $runId, $missed ? 'missed' : 'active', $missed ? 'done' : 'ingest', $s['hours_back'], $s['episode_minutes'],
                    $f($o['start']), $f($o['cutoff']), $f($o['ready']), $owner, $missed ? 'This run could not start in time.' : null, $at, $at, $missed ? $at : null]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->audit->record(null, $missed ? 'automation.missed' : 'automation.start', 'run', $public ?? (string) $s['id'], ['schedule' => (int) $s['id'], 'date' => $o['date']]);
        return !$missed;
    }

    private function collect(): ?array
    {
        $last = $this->schedules->state('collection');
        if ($last !== null && $this->clock->nowUtc()->getTimestamp() - self::ts($last['at']) < self::COLLECT_MINUTES * 60) {
            return null;
        }
        $hours = 0;
        foreach ($this->schedules->all() as $s) {
            if ((int) $s['enabled'] === 1) {
                $hours = max($hours, (int) $s['hours_back']);
            }
        }
        if ($hours === 0) {
            return null;
        }
        $this->schedules->setState('collection', ['at' => $this->now()]);
        $r = $this->ingest->collect(min(ScheduleService::MAX_HOURS_BACK, max(24, $hours)));
        $this->schedules->setState('collection', ['at' => $this->now()] + $r);
        return $r;
    }

    private function work(float $began, int $seconds, bool $wait): int
    {
        $steps = 0;
        $idle = 0;
        while (microtime(true) - $began < $seconds && $steps < 400) {
            if (!$this->enabled()) {
                break;
            }
            $a = $this->db->pdo()->query("SELECT * FROM automatic_runs WHERE state = 'active' ORDER BY id LIMIT 1")->fetch();
            if ($a === false) {
                if ($this->startDue() > 0) {
                    continue;
                }
                break;
            }
            if ($this->clock->nowUtc()->getTimestamp() < self::ts($a['cutoff_at'])) {
                break;
            }
            $elapsed = microtime(true) - $began;
            $worst = $this->worstCase($a);
            if ($elapsed + $worst > self::CEILING_SECONDS && $steps > 0) {
                break;
            }
            $before = $this->fingerprint($a);
            try {
                $this->advance($a);
            } catch (\Throwable $e) {
                $this->logger->log('error', 'automation_failed', ['run' => $a['run_id'], 'type' => $e::class, 'line' => $e->getLine()]);
                $this->end($a, 'failed', 'The automatic run stopped unexpectedly. Finished work is kept.');
            }
            if (PHP_SAPI === 'cli') {
                @set_time_limit(0);
            }
            $steps++;
            $after = $this->byId((int) $a['id']);
            if ($after['state'] !== 'active') {
                continue;
            }
            if ($this->fingerprint($after) === $before) {
                if (!$wait || ++$idle > 20) {
                    break;
                }
                sleep(3);
            } else {
                $idle = 0;
            }
        }
        return $steps;
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $run */
    private function advanceFilter(array $a, array $run): void
    {
        $this->stage($a, 'filter');
        $row = $this->deals->forRun((int) $run['id']);
        if ($row === null) {
            return;
        }
        if (in_array($row['state'], ['pending', 'failed'], true)) {
            if ($row['state'] === 'failed') {
                $this->stop($a, (string) $row['error_summary']);
                return;
            }
            $quote = $this->deals->quote($run);
            if (!$quote['allowed']) {
                $this->stop($a, implode(' ', $quote['reasons']));
                return;
            }
            $result = $this->deals->confirm($run, (int) $a['owner_id'], $quote['token']);
            if (!$result['ok']) {
                $this->stop($a, (string) $result['error']);
            }
            return;
        }
        if ($row['state'] === 'active') {
            $this->deals->advance($run);
            $row = $this->deals->forRun((int) $run['id']);
            if (($row['state'] ?? '') === 'failed') {
                $this->stop($a, (string) $row['error_summary']);
                return;
            }
        }
        if (($row['state'] ?? '') === 'done') {
            $this->worker->runFor((int) $run['id'], 20);
        }
    }

    private function worstCase(array $a): int
    {
        $runId = (int) $a['run_id'];
        return match ($a['stage']) {
            'ingest' => 40,
            'filter' => 45,
            'draft' => 45,
            'audio' => 60,
            'finish' => match ($this->finish->forRun($runId)['step'] ?? '') {
                'image' => 170,
                'measure', 'master', 'measure_wait', 'master_wait' => 100,
                default => 60,
            },
            default => 30,
        };
    }

    private function fingerprint(array $a): string
    {
        $id = (int) $a['run_id'];
        $row = $this->db->pdo()->query("SELECT
            (SELECT CONCAT(state, current_stage) FROM runs WHERE id = {$id}) AS r,
            (SELECT CONCAT(state, round) FROM deal_filters WHERE run_id = {$id}) AS df,
            (SELECT COUNT(*) FROM stage_runs WHERE run_id = {$id} AND state = 'succeeded') AS s,
            (SELECT CONCAT(state, stage, MD5(plan_json)) FROM live_drafts WHERE run_id = {$id}) AS d,
            (SELECT GROUP_CONCAT(c.state) FROM live_draft_calls c JOIN live_drafts d ON d.id = c.draft_id WHERE d.run_id = {$id}) AS dc,
            (SELECT CONCAT(state, (SELECT COUNT(*) FROM live_audio_clips c WHERE c.audio_id = live_audio.id AND c.state = 'done')) FROM live_audio WHERE run_id = {$id} AND kind = 'mix') AS au,
            (SELECT CONCAT(state, step, MD5(work_json)) FROM live_finishes WHERE run_id = {$id}) AS f")->fetch();
        return json_encode([$a['stage'], $row]);
    }

    private function advance(array $a): void
    {
        $runId = (int) $a['run_id'];
        $owner = (int) $a['owner_id'];
        $run = $this->run($runId);
        if (!FeedMode::isLiveFeeds($run)) {
            $this->end($a, 'failed', 'Automatic runs only use live feeds.');
            return;
        }
        if ($run['state'] === RunState::CANCELLED) {
            $this->end($a, 'cancelled', 'The run was cancelled.');
            return;
        }
        $now = $this->clock->nowUtc()->getTimestamp();
        if ($now < self::ts($a['cutoff_at'])) {
            return;
        }
        if ($now - max(self::ts($a['created_at']), self::ts($a['cutoff_at'])) > self::MAX_RUN_HOURS * 3600) {
            $this->end($a, 'failed', 'The automatic run did not finish within ' . self::MAX_RUN_HOURS . ' hours. Finished work is kept.');
            return;
        }
        if (in_array($run['state'], [RunState::QUEUED, RunState::RUNNING, RunState::WAITING_RETRY], true)) {
            $this->db->pdo()->prepare("UPDATE stage_runs SET state = 'pending', lease_token = NULL, lease_until = NULL WHERE run_id = ? AND state = 'running' AND lease_until < UTC_TIMESTAMP(6)")->execute([$runId]);
            $this->worker->runFor($runId, 20);
            $run = $this->run($runId);
            if ($this->deals !== null && $this->deals->waiting($runId)) {
                $this->advanceFilter($a, $run);
                $run = $this->run($runId);
            }
            if (in_array($run['state'], [RunState::QUEUED, RunState::RUNNING, RunState::WAITING_RETRY], true)) {
                return;
            }
        }
        if ($run['state'] === RunState::FAILED) {
            $this->end($a, 'failed', (string) ($run['error_summary'] ?: 'Collecting stories failed.'));
            return;
        }
        if ($run['state'] !== RunState::AWAITING_APPROVAL) {
            $this->end($a, $run['state'] === RunState::CANCELLED ? 'cancelled' : 'failed', 'The run is no longer available for automatic production.');
            return;
        }

        $draft = $this->drafts->forRun($runId);
        if ($draft === null) {
            $this->stage($a, 'draft');
            $q = $this->drafts->quote($run);
            if ($q['plan']['stories'] === []) {
                $this->end($a, 'quiet', 'No new or updated stories were found for this run, so no episode was made.');
                return;
            }
            if (!$q['allowed']) {
                $this->stop($a, implode(' ', $q['reasons']));
                return;
            }
            $r = $this->drafts->confirm($run, $owner, $q['token']);
            if (!$r['ok']) {
                $this->stop($a, (string) $r['error']);
            }
            return;
        }
        if ($draft['state'] === 'active') {
            $this->stage($a, 'draft');
            $this->drafts->advance($run);
            $draft = $this->drafts->forRun($runId);
            if ($draft['state'] === 'active') {
                return;
            }
        }
        if ($draft['state'] !== 'done') {
            $why = (string) $draft['error_summary'];
            if (str_starts_with($why, 'Research found no usable claims')) {
                $this->end($a, 'quiet', 'Research found nothing usable in today\'s stories, so no episode was made.');
                return;
            }
            $this->stop($a, $why);
            return;
        }

        $mix = $this->audio->job($runId, 'mix');
        if ($mix === null) {
            $this->stage($a, 'audio');
            $q = $this->audio->quote($run, 'mix');
            if (!$q['allowed']) {
                $this->stop($a, implode(' ', $q['reasons']));
                return;
            }
            $r = $this->audio->confirm($run, 'mix', $owner, $q['token']);
            if (!$r['ok']) {
                $this->stop($a, (string) $r['error']);
            }
            return;
        }
        if ($mix['state'] === 'active') {
            $this->stage($a, 'audio');
            $this->audio->advance($run, 'mix');
            $mix = $this->audio->job($runId, 'mix');
            if ($mix['state'] === 'active') {
                return;
            }
        }
        if ($mix['state'] !== 'done') {
            $this->stop($a, (string) $mix['error_summary']);
            return;
        }

        $job = $this->finish->forRun($runId);
        if ($job === null) {
            $this->stage($a, 'finish');
            $choice = ['audio' => 'master', 'art' => $this->config()['art']];
            $q = $this->finish->quote($run, $choice);
            if (!$q['allowed']) {
                $this->stop($a, implode(' ', $q['reasons']));
                return;
            }
            $r = $this->finish->confirm($run, $owner, $q['token'], $choice);
            if (!$r['ok']) {
                $this->stop($a, (string) $r['error']);
            }
            return;
        }
        if ($job['state'] === 'active') {
            $this->stage($a, 'finish');
            $this->finish->advance($run);
            $job = $this->finish->forRun($runId);
            if ($job['state'] === 'active') {
                return;
            }
        }
        if ($job['state'] === 'published') {
            $this->end($a, 'published', 'The episode is published.');
            return;
        }
        if ($job['state'] !== 'ready') {
            $this->stop($a, (string) ($job['error_summary'] ?: 'Finishing the episode failed.'));
            return;
        }
        $this->stage($a, 'publish');
        $this->publish($a, $run, $job);
    }

    private function publish(array $a, array $run, array $job): void
    {
        $late = $this->clock->nowUtc()->getTimestamp() > self::ts($a['ready_at']);
        if ($late) {
            $this->db->pdo()->prepare('UPDATE automatic_runs SET late = 1 WHERE id = ?')->execute([$a['id']]);
        }
        $title = (string) $job['package']['title'];
        $ready = ScheduleService::local($a['ready_at'], 'H:i');
        if ($late && $this->schedules->latePolicy() === 'hold') {
            $this->end($a, 'held', '"' . $title . '" finished after its ' . $ready . ' ready-by time and is held for review.');
            return;
        }
        if ($this->config()['publish'] !== 'auto') {
            $this->end($a, 'held', '"' . $title . '" passed its checks and is waiting for your review.');
            return;
        }
        if ($this->byId((int) $a['id'])['state'] !== 'active' || !$this->enabled()) {
            return;
        }
        $r = $this->episodes->publish($run, (int) $a['owner_id'], 'Published automatically by the scheduled run "' . $a['name'] . '".', $late ? 'This episode was published after its scheduled ' . $ready . ' ready-by time.' : null);
        if (!$r['ok']) {
            $this->end($a, 'failed', (string) $r['error']);
            return;
        }
        $this->end($a, 'published', '"' . $title . '" is published' . ($late ? ' as a late edition.' : '.'));
    }

    public static function isBudget(string $why): bool
    {
        return preg_match('/would go over the (monthly|per-run) limit|spending limit is set|would go over the amount confirmed/i', $why) === 1;
    }

    private function stop(array $a, string $why): void
    {
        $this->end($a, self::isBudget($why) ? 'budget' : 'failed', $why !== '' ? $why : 'The automatic run stopped.');
    }

    private function stage(array $a, string $stage): void
    {
        if ($a['stage'] !== $stage) {
            $this->db->pdo()->prepare("UPDATE automatic_runs SET stage = ?, updated_at = ? WHERE id = ? AND state = 'active'")->execute([$stage, $this->now(), $a['id']]);
        }
    }

    private function end(array $a, string $state, string $summary): void
    {
        $summary = mb_substr($summary, 0, 255);
        $at = $this->now();
        $stmt = $this->db->pdo()->prepare("UPDATE automatic_runs SET state = ?, stage = 'done', summary = ?, updated_at = ?, finished_at = ? WHERE id = ? AND state = 'active'");
        $stmt->execute([$state, $summary, $at, $at, $a['id']]);
        if ($stmt->rowCount() !== 1) {
            return;
        }
        $run = $this->run((int) $a['run_id']);
        $this->audit->record(null, 'automation.' . $state, 'run', (string) $run['public_id'], ['summary' => $summary]);
        $kind = match ($state) { 'published' => 'ready', 'held' => 'held', 'failed' => 'failed', 'budget' => 'budget', default => null };
        if ($kind !== null) {
            $spend = $this->gate->spend((int) $a['run_id']);
            $cost = ' Spent on this run: ' . Money::gbpFromMicros($spend['committed'] + $spend['reserved']) . '.';
            $this->notifications->queue($kind, (int) $a['run_id'], (string) $run['public_id'], (string) $a['name'], (string) $a['local_date'], $summary . $cost);
        }
    }

    public function cancel(int $id, int $userId): void
    {
        $a = $this->byId($id);
        if ($a === null || $a['state'] !== 'active') {
            throw new \InvalidArgumentException('That run is no longer in progress.');
        }
        $pdo = $this->db->pdo();
        $run = $this->run((int) $a['run_id']);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM editions WHERE id = ? FOR UPDATE')->execute([$run['edition_id']]);
            $pdo->prepare('SELECT id FROM runs WHERE id = ? FOR UPDATE')->execute([$run['id']]);
            $published = $pdo->prepare("SELECT id FROM episodes WHERE edition_id = ? AND status = 'published'");
            $published->execute([$run['edition_id']]);
            if ($published->fetchColumn() !== false) {
                $pdo->rollBack();
                throw new \InvalidArgumentException('That episode has already been published.');
            }
            $at = $this->now();
            $stmt = $pdo->prepare("UPDATE automatic_runs SET state = 'cancelled', stage = 'done', summary = 'Cancelled by the owner.', updated_at = ?, finished_at = ? WHERE id = ? AND state = 'active'");
            $stmt->execute([$at, $at, $id]);
            if ($stmt->rowCount() !== 1) {
                $pdo->rollBack();
                throw new \InvalidArgumentException('That run is no longer in progress.');
            }
            $pdo->prepare("UPDATE runs SET state = 'cancelled', completed_at = ?, error_code = 'cancelled', error_summary = 'Cancelled by the owner.' WHERE id = ?")->execute([$this->db->now(), $run['id']]);
            $pdo->prepare("UPDATE stage_runs SET state = 'cancelled' WHERE run_id = ? AND state IN ('pending', 'retry_wait')")->execute([$run['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->audit->record($userId, 'automation.cancel', 'run', (string) $run['public_id']);
        $this->settleCancelled((int) $run['id']);
    }

    /** Closes work left open by a cancelled run once no step is still in flight. */
    public function settleCancelled(?int $only = null): void
    {
        $pdo = $this->db->pdo();
        $ids = $only !== null ? [$only] : array_map('intval', $pdo->query("SELECT run_id FROM automatic_runs WHERE state = 'cancelled' AND run_id IS NOT NULL ORDER BY id DESC LIMIT 10")->fetchAll(\PDO::FETCH_COLUMN));
        foreach ($ids as $runId) {
            $busy = $pdo->query("SELECT (SELECT COUNT(*) FROM live_drafts WHERE run_id = {$runId} AND lease_until > UTC_TIMESTAMP(6)) + (SELECT COUNT(*) FROM live_audio WHERE run_id = {$runId} AND lease_until > UTC_TIMESTAMP(6)) + (SELECT COUNT(*) FROM live_finishes WHERE run_id = {$runId} AND lease_until > UTC_TIMESTAMP(6)) + (SELECT COUNT(*) FROM deal_filters WHERE run_id = {$runId} AND lease_until > UTC_TIMESTAMP(6))")->fetchColumn();
            if ((int) $busy > 0) {
                continue;
            }
            foreach ($pdo->query("SELECT id, predicted_cost_micros FROM provider_requests WHERE run_id = {$runId} AND status = 'reserved'")->fetchAll() as $r) {
                $this->gate->settle((int) $r['id'], (int) $r['predicted_cost_micros'], ['assumed' => true], 'Run cancelled while a call was open; the reserved amount is counted as spent.');
            }
            foreach (['live_drafts', 'live_audio', 'live_finishes', 'deal_filters'] as $table) {
                $pdo->prepare("UPDATE {$table} SET state = 'failed', error_summary = 'Cancelled by the owner.', updated_at = ? WHERE run_id = ? AND state = 'active'")->execute([$this->db->now(), $runId]);
            }
        }
    }

    public function byId(int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM automatic_runs WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function recent(int $limit = 15): array
    {
        return $this->db->pdo()->query('SELECT a.*, r.public_id AS run_public_id, f.state AS finish_state FROM automatic_runs a LEFT JOIN runs r ON r.id = a.run_id LEFT JOIN live_finishes f ON f.run_id = a.run_id ORDER BY a.id DESC LIMIT ' . $limit)->fetchAll();
    }

    private function run(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT r.*, e.local_date, e.edition_type, e.cutoff_at, e.scheduled_at FROM runs r JOIN editions e ON e.id = r.edition_id WHERE r.id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    private function now(): string
    {
        return $this->clock->nowUtc()->format('Y-m-d H:i:s.u');
    }

    private static function ts(string $at): int
    {
        return (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->getTimestamp();
    }
}
