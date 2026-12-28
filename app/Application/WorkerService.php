<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Editorial\CanonicalUrl;
use MorningBrief\Domain\Editorial\Exclusions;
use MorningBrief\Domain\Editorial\Ranking;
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
        private readonly string $owner = 'worker',
    ) {
    }

    public function run(int $maxSeconds = 120): int
    {
        $deadline = time() + max(1, $maxSeconds);
        $processed = 0;
        while (time() < $deadline) {
            $unit = $this->claim();
            if ($unit === null) {
                break;
            }
            $this->execute($unit);
            $processed++;
        }
        return $processed;
    }

    /** @return array<string, mixed>|null */
    private function claim(): ?array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $now = $this->db->now();
            $stmt = $pdo->query(
                "SELECT s.*, r.state AS run_state, r.mode, r.public_id AS run_public_id, r.edition_id
                 FROM stage_runs s
                 JOIN runs r ON r.id = s.run_id
                 WHERE s.state IN ('pending', 'retry_wait')
                   AND (s.next_attempt_at IS NULL OR s.next_attempt_at <= UTC_TIMESTAMP(6))
                   AND r.state IN ('queued', 'running', 'waiting_retry')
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
            $result = match ($stage) {
                'plan' => $this->plan($unit),
                'ingest' => $this->ingest($unit),
                'discover' => $this->discover($unit),
                'select' => $this->select($unit),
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

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function plan(array $unit): array
    {
        return ['state' => 'succeeded', 'progress' => ['snapshot' => $this->settings->latestVersionId()]];
    }

    /** @param array<string, mixed> $unit @return array{state:string,progress?:array<string,mixed>,error?:string} */
    private function ingest(array $unit): array
    {
        $sources = array_values(array_filter($this->settings->sources(), static fn (array $s): bool => (int) $s['enabled'] === 1));
        if ($sources === []) {
            return ['state' => 'succeeded', 'progress' => ['sources' => 0, 'note' => 'No enabled feeds. Paid or scraped sources stay off until added.']];
        }
        $canonical = new CanonicalUrl();
        $exclusions = new Exclusions();
        $rules = $this->settings->exclusions();
        $saved = 0;
        $adapter = $this->adapters->feed();
        foreach ($sources as $source) {
            $result = $adapter->execute([
                'url' => $source['normalized_url'],
                'etag' => $source['etag'],
                'last_modified' => $source['last_modified'],
            ], hash('sha256', 'feed:' . $source['id'] . ':' . $unit['run_id']));
            $this->recordIngest((int) $unit['run_id'], (int) $source['id'], $source['normalized_url'], $result->ok ? 200 : 0, $result->errorCode);
            if (!$result->ok) {
                continue;
            }
            foreach ($result->data['items'] as $item) {
                if (($item['url'] ?? '') === '' || ($item['title'] ?? '') === '') {
                    continue;
                }
                $blocked = $exclusions->evaluate($item['title'] . ' ' . ($item['summary'] ?? ''), $rules);
                if ($blocked['blocked']) {
                    continue;
                }
                try {
                    $url = $canonical->normalise($item['url']);
                    $hash = $canonical->hash($item['url']);
                } catch (\Throwable) {
                    continue;
                }
                $ins = $this->db->pdo()->prepare(
                    'INSERT IGNORE INTO articles (source_id, canonical_url, url_hash, original_url, title, publisher, published_at, retrieved_at, fingerprint, allowed_excerpt, metadata_json)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $fingerprint = hash('sha256', mb_strtolower($item['title'] . '|' . ($item['summary'] ?? '')));
                $ins->execute([
                    $source['id'], $url, $hash, $item['url'], $item['title'], $source['publisher'],
                    $item['published_at'], $this->db->now(), $fingerprint, $item['summary'] ?? null,
                    json_encode(['guid' => $item['guid'] ?? null], JSON_UNESCAPED_SLASHES),
                ]);
                $saved++;
            }
        }
        return ['state' => 'succeeded', 'progress' => ['articles' => $saved, 'sources' => count($sources)]];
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
        $articles = $this->db->pdo()->query('SELECT id, title, published_at FROM articles ORDER BY published_at DESC, id ASC LIMIT 200')->fetchAll();
        $ranking = new Ranking();
        $clusters = [];
        foreach ($articles as $article) {
            $placed = false;
            foreach ($clusters as &$cluster) {
                if ($ranking->titleOverlap($cluster['title'], $article['title']) >= 0.7) {
                    $cluster['article_ids'][] = $article['id'];
                    $placed = true;
                    break;
                }
            }
            unset($cluster);
            if (!$placed) {
                $clusters[] = ['title' => $article['title'], 'article_ids' => [$article['id']]];
            }
        }
        return ['state' => 'succeeded', 'progress' => ['clusters' => count($clusters), 'note' => 'Selection is inspectable in admin. No episode is published from this slice.']];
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
            'package', 'validate' => 'Packaging waits for validated audio, artwork and transcript artifacts.',
            'publish' => 'Automatic publication stays disabled. A faux finished edition is not created.',
            'notify' => 'Notifications wait for SMTP setup. Publication is independent of mail.',
            default => 'Stage is not available in this slice.',
        };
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
        $this->db->pdo()->prepare('UPDATE runs SET state = ?, error_code = ?, error_summary = ?, completed_at = ? WHERE id = ?')
            ->execute([RunState::FAILED, $code, $summary, $this->db->now(), $runId]);
    }

    private function recordIngest(int $runId, int $sourceId, string $url, int $status, ?string $error): void
    {
        $host = parse_url($url, PHP_URL_HOST) ?: 'source';
        $this->db->pdo()->prepare(
            'INSERT INTO ingest_events (run_id, source_id, kind, query_or_url_redacted, response_status, elapsed_ms, error_code, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$runId, $sourceId, 'feed', $host, $status, 0, $error, $this->db->now()]);
    }
}
