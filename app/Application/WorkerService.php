<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Pipeline\RunState;
use MorningBrief\Domain\Pipeline\Stages;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Logger;
use MorningBrief\Infrastructure\Uuid;

final class WorkerService
{
    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly AdapterFactory $adapters,
        private readonly Clock $clock,
        private readonly Logger $logger,
        private readonly IngestService $ingest,
        private readonly SelectionService $selection,
        private readonly ResearchService $research,
        private readonly ScriptService $script,
        private readonly SynthesiseService $synthesise,
        private readonly AssembleService $assemble,
        private readonly ArtworkService $artwork,
        private readonly PackageService $package,
        private readonly ValidateService $validate,
        private readonly PublishService $publish,
        private readonly string $owner = 'worker',
        private readonly ?DealFilterService $deals = null,
    ) {
    }

    public function run(int $maxSeconds = 120): int
    {
        $deadline = time() + max(1, $maxSeconds);
        $processed = 0;
        while (time() < $deadline) {
            // Leave a live-feed ingest for the next pass when too little time remains for its feed budget.
            $allowLiveIngest = $processed === 0 || ($deadline - time()) >= (int) ceil(IngestService::LIVE_BUDGET_SECONDS) + 2;
            $unit = $this->claim($allowLiveIngest);
            if ($unit === null) {
                break;
            }
            $this->execute($unit);
            $processed++;
        }
        return $processed;
    }

    /** Runs the queued stages of one run only. */
    public function runFor(int $runId, int $maxSeconds = 30): int
    {
        $deadline = time() + max(1, $maxSeconds);
        $processed = 0;
        while ($processed === 0 || time() < $deadline) {
            $unit = $this->claim(true, $runId);
            if ($unit === null) {
                break;
            }
            $this->execute($unit);
            $processed++;
        }
        return $processed;
    }

    /** @return array<string, mixed>|null */
    private function claim(bool $allowLiveIngest = true, ?int $runId = null): ?array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $now = $this->db->now();
            $stmt = $pdo->query(
                "SELECT s.*, r.state AS run_state, r.mode, r.feed_mode, r.public_id AS run_public_id, r.edition_id
                 FROM stage_runs s
                 JOIN runs r ON r.id = s.run_id
                 WHERE s.state IN ('pending', 'retry_wait')
                   AND (s.next_attempt_at IS NULL OR s.next_attempt_at <= UTC_TIMESTAMP(6))
                   AND r.state IN ('queued', 'running', 'waiting_retry')"
                   . ($allowLiveIngest ? '' : " AND NOT (r.feed_mode = 'live_feeds' AND s.stage_key = 'ingest')")
                   . ($runId === null ? '' : ' AND r.id = ' . $runId)
                   . " AND NOT EXISTS (SELECT 1 FROM automatic_runs a WHERE a.run_id = r.id AND a.cutoff_at > '" . $this->clock->nowUtc()->format('Y-m-d H:i:s.u') . "')"
                   . " AND NOT (r.feed_mode = 'live_feeds' AND s.stage_key = 'select' AND EXISTS (SELECT 1 FROM deal_filters df WHERE df.run_id = r.id AND df.state NOT IN ('done', 'skipped')))" . "
                 ORDER BY s.id ASC
                 LIMIT 1
                 FOR UPDATE"
            );
            $row = $stmt->fetch();
            if ($row === false) {
                $pdo->commit();
                return null;
            }
            $token = Uuid::v4();
            $until = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 minutes')->format('Y-m-d H:i:s.u');
            $upd = $pdo->prepare('UPDATE stage_runs SET state = ?, lease_owner = ?, lease_token = ?, lease_until = ?, heartbeat_at = ?, started_at = COALESCE(started_at, ?) WHERE id = ?');
            $upd->execute(['running', $this->owner, $token, $until, $now, $now, $row['id']]);
            if ($row['run_state'] === RunState::QUEUED) {
                RunState::assertTransition(RunState::QUEUED, RunState::RUNNING);
                $pdo->prepare('UPDATE runs SET state = ?, started_at = COALESCE(started_at, ?), heartbeat_at = ? WHERE id = ?')
                    ->execute([RunState::RUNNING, $now, $now, $row['run_id']]);
            }
            $pdo->commit();
            $row['lease_token'] = $token;
            return $row;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** @param array<string, mixed> $unit */
    private function execute(array $unit): void
    {
        $stage = (string) $unit['stage_key'];
        try {
            if (FeedMode::isLiveFeeds($unit)) {
                $this->executeLiveFeeds($unit, $stage);
                return;
            }
            $result = match ($stage) {
                'plan' => $this->plan($unit),
                'ingest' => $this->ingest($unit),
                'discover' => $this->discover($unit),
                'select' => $this->select($unit),
                'research' => $this->research->research($unit),
                'script' => $this->script->script($unit),
                'synthesise' => $this->synthesiseStage($unit),
                'assemble' => $this->assembleStage($unit),
                'artwork' => $this->artworkStage($unit),
                'package' => $this->packageStage($unit),
                'validate' => $this->stopOnFailure($unit, 'validate', $this->validate->validate($unit), 'Validation stopped.'),
                'publish' => $this->stopOnFailure($unit, 'publish', $this->publish->publish($unit), 'Publication stopped.'),
                default => $this->blockedPaidOrUnverified($unit),
            };
            $this->finish($unit, $result['state'], $result['error'] ?? null, $result['progress'] ?? []);
            if (($result['state'] ?? '') === 'succeeded') {
                $this->advance($unit, $stage);
            }
        } catch (\Throwable $e) {
            $this->logger->log('error', 'stage_failed', ['stage' => $stage, 'run' => $unit['run_public_id'], 'error' => $e->getMessage()]);
            $this->finish($unit, 'failed', 'stage_exception', ['message' => 'Stage failed']);
            $this->failRun((int) $unit['run_id'], 'stage_exception', 'A stage failed. See the run inspector.');
        }
    }

    /**
     * Live-feed runs only ingest and select. They never reach search, research or any later stage.
     *
     * @param array<string, mixed> $unit
     */
    private function executeLiveFeeds(array $unit, string $stage): void
    {
        if ($stage === 'select' && $this->deals !== null && $this->deals->beforeSelect((int) $unit['run_id'], $this->selection->liveEligible((int) $unit['run_id'])) === 'wait') {
            $this->db->pdo()->prepare('UPDATE stage_runs SET state = ?, lease_token = NULL, lease_until = NULL, progress_json = ? WHERE id = ? AND lease_token = ?')
                ->execute(['pending', json_encode(['note' => 'Waiting for the deal and advert filter.', 'feed_mode' => FeedMode::LIVE_FEEDS], JSON_UNESCAPED_SLASHES), $unit['id'], $unit['lease_token']]);
            $this->db->pdo()->prepare('UPDATE runs SET heartbeat_at = ?, current_stage = ? WHERE id = ?')->execute([$this->db->now(), 'select', $unit['run_id']]);
            return;
        }
        $result = match ($stage) {
            'plan' => $this->plan($unit),
            'ingest' => $this->ingest($unit),
            'discover' => ['state' => 'succeeded', 'progress' => ['searches' => 0, 'note' => 'Wider search is off for live-feed runs. Only your enabled feeds are used.']],
            'select' => $this->select($unit),
            default => ['state' => 'blocked', 'error' => 'live_feeds_selection_only', 'progress' => [
                'note' => 'Live-feed runs stop after selection. No research, audio or publication runs.',
            ]],
        };
        $result['progress'] = ($result['progress'] ?? []) + ['feed_mode' => FeedMode::LIVE_FEEDS];
        $this->finish($unit, $result['state'], $result['error'] ?? null, $result['progress']);
        if ($result['state'] !== 'succeeded') {
            $this->failRun((int) $unit['run_id'], (string) ($result['error'] ?? 'live_feeds_failed'), (string) ($result['progress']['note'] ?? 'The live-feed run stopped.'));
            return;
        }
        if ($stage === 'select') {
            $this->db->pdo()->prepare("UPDATE runs SET state = ?, current_stage = ?, completed_at = ?, error_code = NULL, error_summary = NULL WHERE id = ? AND state <> 'cancelled'")
                ->execute([RunState::AWAITING_APPROVAL, 'select', $this->db->now(), $unit['run_id']]);
            return;
        }
        $this->advance($unit, $stage);
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function plan(array $unit): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT e.cutoff_at, e.local_date FROM editions e JOIN runs r ON r.edition_id = e.id WHERE r.id = ?');
        $stmt->execute([$unit['run_id']]);
        $edition = $stmt->fetch() ?: [];
        return ['state' => 'succeeded', 'progress' => [
            'snapshot' => $this->settings->latestVersionId(),
            'cutoff_at' => $edition['cutoff_at'] ?? null,
            'local_date' => $edition['local_date'] ?? null,
        ]];
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function ingest(array $unit): array
    {
        return $this->ingest->ingest($unit);
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function discover(array $unit): array
    {
        $search = $this->adapters->search();
        if (str_starts_with($search->identity(), 'fixture:') || !$search->credentialsPresent()) {
            return ['state' => 'succeeded', 'progress' => ['searches' => 0, 'note' => 'Wider search skipped: Brave credentials absent or fixture mode. No links invented.']];
        }
        return ['state' => 'blocked', 'error' => 'search_not_run', 'progress' => ['note' => 'Live search waits for budget and setup confirmation.']];
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function select(array $unit): array
    {
        return $this->selection->select($unit);
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function synthesiseStage(array $unit): array
    {
        $result = $this->synthesise->synthesise($unit);
        if (in_array($result['state'] ?? '', ['blocked', 'failed'], true)) {
            $this->db->pdo()->prepare('UPDATE runs SET state = ?, current_stage = ?, error_code = ?, error_summary = ?, heartbeat_at = ? WHERE id = ?')
                ->execute([
                    RunState::FAILED,
                    'synthesise',
                    $result['error'] ?? 'blocked_synthesise',
                    $result['progress']['note'] ?? 'Synthesis stopped.',
                    $this->db->now(),
                    $unit['run_id'],
                ]);
        }
        return $result;
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function assembleStage(array $unit): array
    {
        $result = $this->assemble->assemble($unit);
        if (in_array($result['state'] ?? '', ['blocked', 'failed'], true)) {
            $this->db->pdo()->prepare('UPDATE runs SET state = ?, current_stage = ?, error_code = ?, error_summary = ?, heartbeat_at = ? WHERE id = ?')
                ->execute([
                    RunState::FAILED,
                    'assemble',
                    $result['error'] ?? 'blocked_assemble',
                    $result['progress']['note'] ?? 'Assembly stopped.',
                    $this->db->now(),
                    $unit['run_id'],
                ]);
        }
        return $result;
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function artworkStage(array $unit): array
    {
        $result = $this->artwork->artwork($unit);
        if (in_array($result['state'] ?? '', ['blocked', 'failed'], true)) {
            $this->db->pdo()->prepare('UPDATE runs SET state = ?, current_stage = ?, error_code = ?, error_summary = ?, heartbeat_at = ? WHERE id = ?')
                ->execute([
                    RunState::FAILED,
                    'artwork',
                    $result['error'] ?? 'blocked_artwork',
                    $result['progress']['note'] ?? 'Artwork stopped.',
                    $this->db->now(),
                    $unit['run_id'],
                ]);
        }
        return $result;
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function packageStage(array $unit): array
    {
        $result = $this->package->package($unit);
        if (in_array($result['state'] ?? '', ['blocked', 'failed'], true)) {
            $this->db->pdo()->prepare('UPDATE runs SET state = ?, current_stage = ?, error_code = ?, error_summary = ?, heartbeat_at = ? WHERE id = ?')
                ->execute([
                    RunState::FAILED,
                    'package',
                    $result['error'] ?? 'blocked_package',
                    $result['progress']['note'] ?? 'Packaging stopped.',
                    $this->db->now(),
                    $unit['run_id'],
                ]);
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $unit
     * @param array{state:string,progress?:array<string,mixed>,error?:string} $result
     * @return array{state:string,progress?:array<string,mixed>,error?:string}
     */
    private function stopOnFailure(array $unit, string $stage, array $result, string $fallback): array
    {
        if (in_array($result['state'], ['blocked', 'failed'], true)) {
            $this->db->pdo()->prepare('UPDATE runs SET state = ?, current_stage = ?, error_code = ?, error_summary = ?, heartbeat_at = ? WHERE id = ?')
                ->execute([
                    RunState::FAILED,
                    $stage,
                    $result['error'] ?? 'blocked_' . $stage,
                    $result['progress']['note'] ?? $fallback,
                    $this->db->now(),
                    $unit['run_id'],
                ]);
        }
        return $result;
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function blockedPaidOrUnverified(array $unit): array
    {
        $stage = (string) $unit['stage_key'];
        $reason = match ($stage) {
            'research', 'script' => 'Research and script adapters need OpenAI credentials, a chosen model, budget and setup. No fabricated copy is written.',
            'synthesise' => 'ElevenLabs is not called until setup. No paid TTS request was made.',
            'assemble' => 'Audio assembly is unverified. CloudConvert/Transloadit have not run a live job.',
            'artwork' => 'Artwork generation waits for an image model and credentials. A branded fallback is not published as a finished edition.',
            'package' => 'Packaging waits for validated audio, artwork and transcript artifacts.',
            'notify' => 'Notifications wait for SMTP setup. Publication is independent of mail.',
            default => 'Stage is not available in this slice.',
        };
        if ($stage === 'notify' && $this->publish->isFixtureRun((int) $unit['run_id'])) {
            $reason = 'No notification is sent for fixture material.';
        }
        if ($stage === 'notify') {
            return ['state' => 'skipped', 'progress' => ['note' => $reason]];
        }
        $this->db->pdo()->prepare('UPDATE runs SET state = ?, current_stage = ?, error_code = ?, error_summary = ?, heartbeat_at = ? WHERE id = ?')
            ->execute([RunState::FAILED, $stage, 'blocked_' . $stage, $reason, $this->db->now(), $unit['run_id']]);
        return ['state' => 'blocked', 'error' => 'blocked_' . $stage, 'progress' => ['note' => $reason]];
    }

    /** @param array<string, mixed> $unit @param array<string, mixed> $progress */
    private function finish(array $unit, string $state, ?string $error, array $progress): void
    {
        $this->db->pdo()->prepare(
            'UPDATE stage_runs SET state = ?, error_code = ?, error_summary = ?, progress_json = ?, finished_at = ?, lease_until = NULL WHERE id = ? AND lease_token = ?'
        )->execute([
            $state,
            $error,
            $progress['note'] ?? $error,
            json_encode($progress, JSON_UNESCAPED_SLASHES),
            $this->db->now(),
            $unit['id'],
            $unit['lease_token'],
        ]);
        $this->db->pdo()->prepare('UPDATE runs SET heartbeat_at = ?, current_stage = ? WHERE id = ?')
            ->execute([$this->db->now(), $unit['stage_key'], $unit['run_id']]);
    }

    /** @param array<string, mixed> $unit */
    private function advance(array $unit, string $stage): void
    {
        $next = Stages::next($stage);
        if ($next === null) {
            return;
        }
        $exists = $this->db->pdo()->prepare('SELECT id FROM stage_runs WHERE run_id = ? AND stage_key = ? AND unit_key = ?');
        $exists->execute([$unit['run_id'], $next, 'edition']);
        if (!$exists->fetchColumn()) {
            $this->db->pdo()->prepare('INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state) VALUES (?, ?, ?, 1, ?)')
                ->execute([$unit['run_id'], $next, 'edition', 'pending']);
        }
        $this->db->pdo()->prepare('UPDATE runs SET current_stage = ? WHERE id = ?')->execute([$next, $unit['run_id']]);
    }

    private function failRun(int $runId, string $code, string $summary): void
    {
        $this->db->pdo()->prepare("UPDATE runs SET state = ?, error_code = ?, error_summary = ?, completed_at = ? WHERE id = ? AND state <> 'cancelled'")
            ->execute([RunState::FAILED, $code, $summary, $this->db->now(), $runId]);
    }
}
