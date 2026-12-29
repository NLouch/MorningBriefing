<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Audio\FixtureJoin;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;

final class AssembleService
{
    public function __construct(
        private readonly Database $db,
        private readonly AdapterFactory $adapters,
        private readonly FileStore $store,
        private readonly SettingsService $settings,
        private readonly SynthesiseService $synthesise,
    ) {
    }

    /**
     * @param array<string, mixed> $unit
     * @return array{state:string,progress?:array<string,mixed>,error?:string}
     */
    public function assemble(array $unit): array
    {
        if (!$this->adapters->useFixtures()) {
            return [
                'state' => 'blocked',
                'error' => 'assemble_unverified',
                'progress' => ['note' => 'Live assembly stays blocked until a CloudConvert or Transloadit test job is approved and run. No paid job was started.'],
            ];
        }

        $runId = (int) $unit['run_id'];
        $existing = $this->assemblyForRun($runId);
        if ($existing !== null) {
            return [
                'state' => 'succeeded',
                'progress' => [
                    'assembly_artifact_id' => (int) $existing['id'],
                    'duration_ms' => (int) $existing['duration_ms'],
                    'fixture' => true,
                    'note' => 'The stored fixture assembly was reused. It is labelled test audio. Fixture artwork, packaging and validation can follow. Fixture material is never published.',
                ],
            ];
        }

        $clips = $this->synthesise->clipsForRun($runId);
        if ($clips === []) {
            return [
                'state' => 'failed',
                'error' => 'assemble_no_clips',
                'progress' => ['note' => 'No stored fixture clips were available. No assembly was written.'],
            ];
        }

        $wavs = [];
        foreach ($clips as $clip) {
            if (empty($clip['clip_artifact_id'])) {
                return [
                    'state' => 'failed',
                    'error' => 'assemble_missing_clip',
                    'progress' => ['note' => 'A script line has no fixture clip. No assembly was written.'],
                ];
            }
            $stored = $this->synthesise->fixtureClip((int) $clip['clip_artifact_id']);
            if ($stored === null) {
                return [
                    'state' => 'failed',
                    'error' => 'assemble_missing_clip',
                    'progress' => ['note' => 'A stored fixture clip could not be read. No assembly was written.'],
                ];
            }
            $bytes = file_get_contents((string) $stored['path']);
            if (!is_string($bytes) || $bytes === '') {
                return [
                    'state' => 'failed',
                    'error' => 'assemble_missing_clip',
                    'progress' => ['note' => 'A stored fixture clip could not be read. No assembly was written.'],
                ];
            }
            $wavs[] = $bytes;
        }

        $format = $this->settings->get('format') ?? [];
        $gapMs = (int) round(((float) ($format['segment_gap_seconds'] ?? 0.35)) * 1000);
        try {
            $joined = FixtureJoin::concat($wavs, $gapMs);
        } catch (\Throwable) {
            return [
                'state' => 'failed',
                'error' => 'assemble_join_failed',
                'progress' => ['note' => 'The fixture clips could not be joined. No assembly was written.'],
            ];
        }

        $artifactId = $this->storeAssembly($runId, $joined, count($wavs));
        return [
            'state' => 'succeeded',
            'progress' => [
                'assembly_artifact_id' => $artifactId,
                'clips' => count($wavs),
                'duration_ms' => FixtureJoin::durationMs($joined),
                'fixture' => true,
                'note' => 'The fixture clips were joined into one labelled file. It is test audio, not speech. Fixture artwork, packaging and validation can follow. Fixture material is never published.',
            ],
        ];
    }

    public function requeueBlocked(): int
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->query(
            "SELECT r.id
             FROM runs r
             JOIN stage_runs s ON s.run_id = r.id AND s.stage_key = 'assemble'
             WHERE r.state = 'failed'
               AND r.error_code IN ('blocked_assemble', 'assemble_unverified')
               AND s.state = 'blocked'"
        )->fetchAll();
        $count = 0;
        foreach ($rows as $row) {
            $runId = (int) $row['id'];
            $pdo->prepare(
                "UPDATE stage_runs
                 SET state = 'pending', error_code = NULL, error_summary = NULL, finished_at = NULL, lease_until = NULL
                 WHERE run_id = ? AND stage_key = 'assemble' AND state = 'blocked'"
            )->execute([$runId]);
            $pdo->prepare(
                "UPDATE runs
                 SET state = 'queued', error_code = NULL, error_summary = NULL, completed_at = NULL, current_stage = 'assemble'
                 WHERE id = ?"
            )->execute([$runId]);
            $count++;
        }
        return $count;
    }

    /** @return array<string, mixed>|null */
    public function assemblyForRun(int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id, a.relative_path, a.mime, a.duration_ms, a.kind
             FROM artifact_refs r
             JOIN artifacts a ON a.id = r.artifact_id
             WHERE r.owner_type = 'run' AND r.owner_id = ? AND r.role = 'fixture_assembly' AND a.kind = 'fixture_assembly'
             ORDER BY a.id DESC
             LIMIT 1"
        );
        $stmt->execute([$runId]);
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

    /** @return array<string, mixed>|null */
    public function fixtureAssembly(int $artifactId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id, a.relative_path, a.mime, a.kind
             FROM artifacts a
             JOIN artifact_refs r ON r.artifact_id = a.id
             WHERE a.id = ? AND a.kind = 'fixture_assembly' AND r.owner_type = 'run' AND r.role = 'fixture_assembly'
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

    private function storeAssembly(int $runId, string $bytes, int $clipCount): int
    {
        $sha = hash('sha256', $bytes);
        $relative = $this->store->artifactRelative($sha, 'wav');
        $existing = $this->db->pdo()->prepare('SELECT id, kind FROM artifacts WHERE relative_path = ?');
        $existing->execute([$relative]);
        $row = $existing->fetch();
        if ($row !== false && $row['kind'] !== 'fixture_assembly') {
            // A single clip can be byte-identical to its assembly. Keep the two artifacts apart.
            $relative = $this->store->kindArtifactRelative('fixture_assembly', $sha, 'wav');
            $existing = $this->db->pdo()->prepare('SELECT id, kind FROM artifacts WHERE relative_path = ?');
            $existing->execute([$relative]);
            $row = $existing->fetch();
            if ($row !== false && $row['kind'] !== 'fixture_assembly') {
                throw new \RuntimeException('Fixture assembly path is used by another artifact kind.');
            }
        }
        $this->store->writeAtomic($relative, $bytes);
        $id = $row !== false ? $row['id'] : false;
        if (!$id) {
            $this->db->pdo()->prepare(
                'INSERT INTO artifacts (kind, relative_path, mime, byte_size, sha256, input_hash, duration_ms, meta_json, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                'fixture_assembly',
                $relative,
                'audio/wav',
                strlen($bytes),
                $sha,
                hash('sha256', 'fixture-assembly-v1|' . $runId),
                FixtureJoin::durationMs($bytes),
                json_encode([
                    'fixture' => true,
                    'clips' => $clipCount,
                    'note' => 'Synthetic fixture assembly. Not speech and not a published programme.',
                ], JSON_UNESCAPED_SLASHES),
                'ready',
                $this->db->now(),
            ]);
            $id = (int) $this->db->pdo()->lastInsertId();
        }
        $this->db->pdo()->prepare(
            'INSERT IGNORE INTO artifact_refs (artifact_id, owner_type, owner_id, role) VALUES (?, ?, ?, ?)'
        )->execute([(int) $id, 'run', $runId, 'fixture_assembly']);
        return (int) $id;
    }
}
