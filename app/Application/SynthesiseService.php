<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Audio\FixtureTone;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;

final class SynthesiseService
{
    public function __construct(
        private readonly Database $db,
        private readonly AdapterFactory $adapters,
        private readonly FileStore $store,
    ) {
    }

    /**
     * @param array<string, mixed> $unit
     * @return array{state:string,progress?:array<string,mixed>,error?:string}
     */
    public function synthesise(array $unit): array
    {
        $mode = $this->db->pdo()->prepare('SELECT feed_mode FROM runs WHERE id = ?');
        $mode->execute([(int) $unit['run_id']]);
        if (\MorningBrief\Domain\Pipeline\FeedMode::isLiveFeeds($mode->fetch() ?: [])) {
            return [
                'state' => 'blocked',
                'error' => 'live_feeds_synthesis_blocked',
                'progress' => ['note' => 'Audio is off for live-feed runs. No paid call was made.'],
            ];
        }
        if (!$this->adapters->useFixtures()) {
            return [
                'state' => 'blocked',
                'error' => 'synthesise_paid_blocked',
                'progress' => ['note' => 'Live synthesis stays blocked until ElevenLabs credentials, voices, budget and setup confirmation exist. No paid call was made.'],
            ];
        }

        $runId = (int) $unit['run_id'];
        $segments = $this->segmentsForRun($runId);
        if ($segments === []) {
            return [
                'state' => 'failed',
                'error' => 'synthesise_no_script',
                'progress' => ['note' => 'No stored script segments were available. No fixture clips were written.'],
            ];
        }

        $made = 0;
        foreach ($segments as $segment) {
            if (!empty($segment['clip_artifact_id'])) {
                continue;
            }
            $artifactId = $this->storeClip($segment);
            $this->db->pdo()->prepare(
                'UPDATE segments SET clip_artifact_id = ?, status = ? WHERE id = ?'
            )->execute([$artifactId, 'synthesised', $segment['id']]);
            $made++;
        }

        $clips = $this->clipCount($runId);
        return [
            'state' => 'succeeded',
            'progress' => [
                'clips' => $clips,
                'created' => $made,
                'fixture' => true,
                'note' => 'Fixture tones were stored for the script lines. They are labelled test audio, not speech. Fixture assembly, artwork, packaging and validation can follow. Fixture material is never published.',
            ],
        ];
    }

    public function requeueBlocked(): int
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->query(
            "SELECT r.id
             FROM runs r
             JOIN stage_runs s ON s.run_id = r.id AND s.stage_key = 'synthesise'
             WHERE r.state = 'failed'
               AND r.error_code IN ('blocked_synthesise', 'synthesise_paid_blocked')
               AND s.state = 'blocked'"
        )->fetchAll();
        $count = 0;
        foreach ($rows as $row) {
            $runId = (int) $row['id'];
            $pdo->prepare(
                "UPDATE stage_runs
                 SET state = 'pending', error_code = NULL, error_summary = NULL, finished_at = NULL, lease_until = NULL
                 WHERE run_id = ? AND stage_key = 'synthesise' AND state = 'blocked'"
            )->execute([$runId]);
            $pdo->prepare(
                "UPDATE runs
                 SET state = 'queued', error_code = NULL, error_summary = NULL, completed_at = NULL, current_stage = 'synthesise'
                 WHERE id = ?"
            )->execute([$runId]);
            $count++;
        }
        return $count;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function clipsForRun(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.segment_key, s.speaker, s.display_text, s.chapter_key, s.clip_artifact_id, a.duration_ms, a.mime
             FROM segments s
             JOIN scripts sc ON sc.id = s.script_id
             LEFT JOIN artifacts a ON a.id = s.clip_artifact_id
             WHERE sc.run_id = ?
             ORDER BY s.position ASC, s.id ASC'
        );
        $stmt->execute([$runId]);
        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function fixtureClip(int $artifactId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id, a.relative_path, a.mime, a.kind
             FROM artifacts a
             JOIN segments s ON s.clip_artifact_id = a.id
             WHERE a.id = ? AND a.kind = 'fixture_clip'
             LIMIT 1"
        );
        $stmt->execute([$artifactId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $path = $this->store->resolve((string) $row['relative_path']);
        if (!is_file($path)) {
            return null;
        }
        $row['path'] = $path;
        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function segmentsForRun(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.id, s.segment_key, s.speaker, s.spoken_text, s.clip_artifact_id
             FROM segments s
             JOIN scripts sc ON sc.id = s.script_id
             WHERE sc.run_id = ?
             ORDER BY s.position ASC, s.id ASC'
        );
        $stmt->execute([$runId]);
        return $stmt->fetchAll();
    }

    /** @param array<string, mixed> $segment */
    private function storeClip(array $segment): int
    {
        $speaker = (string) $segment['speaker'];
        $bytes = FixtureTone::wav(FixtureTone::DURATION_MS, FixtureTone::frequencyFor($speaker));
        $sha = hash('sha256', $bytes);
        $relative = $this->store->artifactRelative($sha, 'wav');
        $this->store->writeAtomic($relative, $bytes);

        $existing = $this->db->pdo()->prepare('SELECT id FROM artifacts WHERE relative_path = ?');
        $existing->execute([$relative]);
        $id = $existing->fetchColumn();
        if ($id) {
            return (int) $id;
        }

        $this->db->pdo()->prepare(
            'INSERT INTO artifacts (kind, relative_path, mime, byte_size, sha256, input_hash, duration_ms, meta_json, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            'fixture_clip',
            $relative,
            'audio/wav',
            strlen($bytes),
            $sha,
            hash('sha256', 'fixture-tone-v1|' . $speaker),
            FixtureTone::DURATION_MS,
            json_encode([
                'fixture' => true,
                'speaker' => $speaker,
                'note' => 'Synthetic fixture tone. Not speech and not a published programme.',
            ], JSON_UNESCAPED_SLASHES),
            'ready',
            $this->db->now(),
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function clipCount(int $runId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ? AND s.clip_artifact_id IS NOT NULL'
        );
        $stmt->execute([$runId]);
        return (int) $stmt->fetchColumn();
    }
}
