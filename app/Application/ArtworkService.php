<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Artwork\FixtureCover;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;

final class ArtworkService
{
    public const KIND = 'fixture_artwork';

    public function __construct(
        private readonly Database $db,
        private readonly AdapterFactory $adapters,
        private readonly FileStore $store,
        private readonly SettingsService $settings,
        private readonly AssembleService $assemble,
    ) {
    }

    /**
     * @param array<string, mixed> $unit
     * @return array{state:string,progress?:array<string,mixed>,error?:string}
     */
    public function artwork(array $unit): array
    {
        if (!$this->adapters->useFixtures()) {
            return [
                'state' => 'blocked',
                'error' => 'artwork_paid_blocked',
                'progress' => ['note' => 'Live artwork stays blocked until image credentials, a chosen model, budget and setup confirmation exist. No image-model or paid call was made.'],
            ];
        }

        $runId = (int) $unit['run_id'];
        $existing = $this->artworkForRun($runId);
        if ($existing !== null) {
            return $this->succeeded(
                (int) $existing['id'],
                (int) $existing['width'],
                (int) $existing['height'],
                'The stored fixture cover was reused. It is labelled test material. Fixture packaging and validation can follow. Fixture material is never published.',
            );
        }

        if ($this->assemble->assemblyForRun($runId) === null) {
            return [
                'state' => 'failed',
                'error' => 'artwork_no_assembly',
                'progress' => ['note' => 'No stored fixture assembly was available. No cover was written.'],
            ];
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT e.local_date, v.config_json
             FROM runs r
             JOIN editions e ON e.id = r.edition_id
             LEFT JOIN setting_versions v ON v.id = r.settings_version_id
             WHERE r.id = ?'
        );
        $stmt->execute([$runId]);
        $run = $stmt->fetch();
        if ($run === false) {
            return [
                'state' => 'failed',
                'error' => 'artwork_no_edition',
                'progress' => ['note' => 'No edition was stored for this run. No cover was written.'],
            ];
        }

        $snapshot = json_decode((string) ($run['config_json'] ?? ''), true);
        $programme = is_array($snapshot) && is_array($snapshot['programme'] ?? null)
            ? $snapshot['programme']
            : $this->settings->get('programme');
        $localDate = (string) $run['local_date'];

        try {
            $inputs = FixtureCover::inputs(is_array($programme) ? $programme : [], $localDate);
            $png = FixtureCover::png($inputs);
            $size = getimagesizefromstring($png);
            if ($size === false || $size[0] !== FixtureCover::SIZE || $size[1] !== FixtureCover::SIZE || $size['mime'] !== 'image/png') {
                throw new \RuntimeException('Fixture cover failed validation.');
            }
            $artifactId = $this->storeArtwork($runId, $png, $inputs, $localDate);
        } catch (\Throwable) {
            return [
                'state' => 'failed',
                'error' => 'artwork_render_failed',
                'progress' => ['note' => 'The fixture cover could not be stored. No cover was attached to this run.'],
            ];
        }

        return $this->succeeded($artifactId, FixtureCover::SIZE, FixtureCover::SIZE, 'A labelled fixture cover was drawn from the branding settings and the edition date. Fixture packaging and validation can follow. Fixture material is never published.');
    }

    public function requeueBlocked(): int
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->query(
            "SELECT r.id
             FROM runs r
             JOIN stage_runs s ON s.run_id = r.id AND s.stage_key = 'artwork'
             WHERE r.state = 'failed'
               AND r.error_code IN ('blocked_artwork', 'artwork_paid_blocked')
               AND s.state = 'blocked'"
        )->fetchAll();
        $count = 0;
        foreach ($rows as $row) {
            $runId = (int) $row['id'];
            $pdo->prepare(
                "UPDATE stage_runs
                 SET state = 'pending', error_code = NULL, error_summary = NULL, finished_at = NULL, lease_until = NULL
                 WHERE run_id = ? AND stage_key = 'artwork' AND state = 'blocked'"
            )->execute([$runId]);
            $pdo->prepare(
                "UPDATE runs
                 SET state = 'queued', error_code = NULL, error_summary = NULL, completed_at = NULL, current_stage = 'artwork'
                 WHERE id = ?"
            )->execute([$runId]);
            $count++;
        }
        return $count;
    }

    /** @return array<string, mixed>|null */
    public function artworkForRun(int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.id, a.relative_path, a.mime, a.kind, a.meta_json
             FROM artifact_refs r
             JOIN artifacts a ON a.id = r.artifact_id
             WHERE r.owner_type = ? AND r.owner_id = ? AND r.role = ? AND a.kind = ?
             ORDER BY a.id DESC
             LIMIT 1'
        );
        $stmt->execute(['run', $runId, self::KIND, self::KIND]);
        return $this->resolved($stmt->fetch());
    }

    /** @return array<string, mixed>|null */
    public function fixtureArtwork(int $artifactId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.id, a.relative_path, a.mime, a.kind, a.meta_json
             FROM artifacts a
             JOIN artifact_refs r ON r.artifact_id = a.id
             WHERE a.id = ? AND a.kind = ? AND a.mime = ? AND r.owner_type = ? AND r.role = ?
             LIMIT 1'
        );
        $stmt->execute([$artifactId, self::KIND, 'image/png', 'run', self::KIND]);
        return $this->resolved($stmt->fetch());
    }

    /** @param array<string, mixed>|false $row @return array<string, mixed>|null */
    private function resolved(array|false $row): ?array
    {
        if ($row === false) {
            return null;
        }
        $path = $this->store->resolve((string) $row['relative_path']);
        if (!is_file($path)) {
            return null;
        }
        $row['path'] = $path;
        $meta = json_decode((string) ($row['meta_json'] ?? ''), true);
        $row['width'] = is_array($meta) ? (int) ($meta['width'] ?? FixtureCover::SIZE) : FixtureCover::SIZE;
        $row['height'] = is_array($meta) ? (int) ($meta['height'] ?? FixtureCover::SIZE) : FixtureCover::SIZE;
        return $row;
    }

    /** @return array{state:string,progress:array<string,mixed>} */
    private function succeeded(int $artifactId, int $width, int $height, string $note): array
    {
        return [
            'state' => 'succeeded',
            'progress' => [
                'artwork_artifact_id' => $artifactId,
                'width' => $width,
                'height' => $height,
                'fixture' => true,
                'note' => $note,
            ],
        ];
    }

    /** @param array<string, string> $inputs */
    private function storeArtwork(int $runId, string $bytes, array $inputs, string $localDate): int
    {
        $pdo = $this->db->pdo();
        $sha = hash('sha256', $bytes);
        $relative = $this->store->kindArtifactRelative(self::KIND, $sha, 'png');

        $existing = $pdo->prepare('SELECT id, kind FROM artifacts WHERE relative_path = ?');
        $existing->execute([$relative]);
        $row = $existing->fetch();
        if ($row !== false && $row['kind'] !== self::KIND) {
            throw new \RuntimeException('Fixture cover path is used by another artifact kind.');
        }

        $this->store->writeAtomic($relative, $bytes);
        if ($row !== false) {
            $id = (int) $row['id'];
        } else {
            $now = $this->db->now();
            $pdo->prepare(
                'INSERT INTO artifacts (kind, relative_path, mime, byte_size, sha256, input_hash, meta_json, status, created_at, validated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                self::KIND,
                $relative,
                'image/png',
                strlen($bytes),
                $sha,
                hash('sha256', FixtureCover::VERSION . '|' . json_encode($inputs)),
                json_encode([
                    'fixture' => true,
                    'renderer' => FixtureCover::VERSION,
                    'width' => FixtureCover::SIZE,
                    'height' => FixtureCover::SIZE,
                    'local_date' => $localDate,
                    'wordmark' => $inputs['wordmark'],
                    'note' => 'Synthetic fixture cover. Not generated by an image model and not a published programme.',
                ], JSON_UNESCAPED_SLASHES),
                'ready',
                $now,
                $now,
            ]);
            $id = (int) $pdo->lastInsertId();
        }

        // Drop any earlier reference whose file went missing, so a run has one cover.
        $pdo->prepare("DELETE FROM artifact_refs WHERE owner_type = 'run' AND owner_id = ? AND role = ? AND artifact_id <> ?")
            ->execute([$runId, self::KIND, $id]);
        $pdo->prepare(
            "INSERT IGNORE INTO artifact_refs (artifact_id, owner_type, owner_id, role) VALUES (?, 'run', ?, ?)"
        )->execute([$id, $runId, self::KIND]);
        return $id;
    }
}
