<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Database;

/**
 * Gate for the publish stage. Fixture material is refused here before any
 * publication could happen, whatever mode the worker is running in.
 */
final class PublishService
{
    public function __construct(
        private readonly Database $db,
        private readonly AdapterFactory $adapters,
    ) {
    }

    /**
     * @param array<string, mixed> $unit
     * @return array{state:string,progress?:array<string,mixed>,error?:string}
     */
    public function publish(array $unit): array
    {
        $mode = $this->db->pdo()->prepare('SELECT feed_mode FROM runs WHERE id = ?');
        $mode->execute([(int) $unit['run_id']]);
        if (FeedMode::isLiveFeeds($mode->fetch() ?: [])) {
            return [
                'state' => 'blocked',
                'error' => 'live_feeds_not_publishable',
                'progress' => [
                    'feed_mode' => FeedMode::LIVE_FEEDS,
                    'note' => 'Live-feed runs stop after selection and are never published. No episode was created.',
                ],
            ];
        }
        if ($this->isFixtureRun((int) $unit['run_id'])) {
            return [
                'state' => 'blocked',
                'error' => 'fixture_not_publishable',
                'progress' => [
                    'fixture' => true,
                    'note' => 'Publication is blocked because fixture material is never published. No episode was created.',
                ],
            ];
        }
        return [
            'state' => 'blocked',
            'error' => 'blocked_publish',
            'progress' => ['note' => 'Automatic publication stays disabled. A faux finished edition is not created.'],
        ];
    }

    public function isFixtureRun(int $runId): bool
    {
        return $this->adapters->useFixtures() || $this->hasFixtureMaterial($runId);
    }

    /** Whether this run itself holds fixture material, whatever the server's adapter mode. */
    public function hasFixtureMaterial(int $runId): bool
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM artifact_refs r JOIN artifacts a ON a.id = r.artifact_id
             WHERE r.owner_type = 'run' AND r.owner_id = ? AND (a.kind LIKE 'fixture\\_%' OR r.role LIKE 'fixture\\_%')"
        );
        $stmt->execute([$runId]);
        if ((int) $stmt->fetchColumn() > 0) {
            return true;
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM scripts WHERE run_id = ? AND model = 'fixture'");
        $stmt->execute([$runId]);
        if ((int) $stmt->fetchColumn() > 0) {
            return true;
        }
        $stmt = $pdo->prepare("SELECT progress_json FROM stage_runs WHERE run_id = ? AND stage_key <> 'publish' AND progress_json IS NOT NULL");
        $stmt->execute([$runId]);
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $json) {
            $progress = json_decode((string) $json, true);
            if (is_array($progress) && ($progress['fixture'] ?? false) === true) {
                return true;
            }
        }
        return false;
    }
}
