<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Package\FixturePackage;
use MorningBrief\Domain\Validation\FixtureValidation;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;

final class ValidateService
{
    public const KIND = 'fixture_validation';

    public function __construct(
        private readonly Database $db,
        private readonly AdapterFactory $adapters,
        private readonly FileStore $store,
    ) {
    }

    /**
     * Checks run afresh each time. An unchanged result reuses the same stored report.
     *
     * @param array<string, mixed> $unit
     * @return array{state:string,progress?:array<string,mixed>,error?:string}
     */
    public function validate(array $unit): array
    {
        if (!$this->adapters->useFixtures()) {
            return [
                'state' => 'blocked',
                'error' => 'validate_unverified',
                'progress' => ['note' => 'Live validation stays blocked until production packaging exists. No paid call was made.'],
            ];
        }

        $runId = (int) $unit['run_id'];
        $input = $this->input($runId);
        if ($input === null) {
            return ['state' => 'failed', 'error' => 'validate_no_run', 'progress' => ['note' => 'No edition was stored for this run. Nothing was validated.']];
        }
        $checks = FixtureValidation::checks($input);
        $failed = array_values(array_filter($checks, static fn (array $check): bool => !$check['passed']));
        $report = [
            'schema' => FixtureValidation::VERSION,
            'fixture' => true,
            'publishable' => false,
            'note' => 'Test checks on fixture material only. Passing them does not make this package publishable.',
            'run' => $input['run'],
            'local_date' => $input['local_date'],
            'package' => $input['manifest'] === null ? null : [
                'artifact_id' => $input['manifest']['id'],
                'sha256' => $input['manifest']['sha256'],
            ],
            'passed' => $failed === [],
            'checks' => $checks,
        ];
        $reportId = $this->storeReport($runId, $report);
        $progress = [
            'validation_artifact_id' => $reportId,
            'checks_total' => count($checks),
            'checks_passed' => count($checks) - count($failed),
            'fixture' => true,
        ];
        if ($failed !== []) {
            $code = 'validate_' . $failed[0]['key'];
            $note = sprintf('Fixture test check failed: %s. %s', $failed[0]['label'], $failed[0]['detail']);
            if (count($failed) > 1) {
                $note .= ' ' . (count($failed) - 1) . ' more failed.';
            }
            $progress['note'] = mb_substr($note, 0, 255);
            return ['state' => 'failed', 'error' => $code, 'progress' => $progress];
        }
        $progress['note'] = 'All fixture test checks passed. This does not make the package publishable. Fixture material is never published.';
        return ['state' => 'succeeded', 'progress' => $progress];
    }

    public function requeueBlocked(): int
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->query(
            "SELECT r.id
             FROM runs r
             JOIN stage_runs s ON s.run_id = r.id AND s.stage_key = 'validate'
             WHERE r.state = 'failed'
               AND r.error_code IN ('blocked_validate', 'validate_unverified')
               AND s.state = 'blocked'"
        )->fetchAll();
        $count = 0;
        foreach ($rows as $row) {
            $runId = (int) $row['id'];
            $pdo->prepare(
                "UPDATE stage_runs
                 SET state = 'pending', error_code = NULL, error_summary = NULL, finished_at = NULL, lease_until = NULL
                 WHERE run_id = ? AND stage_key = 'validate' AND state = 'blocked'"
            )->execute([$runId]);
            $pdo->prepare(
                "UPDATE runs
                 SET state = 'queued', error_code = NULL, error_summary = NULL, completed_at = NULL, current_stage = 'validate'
                 WHERE id = ?"
            )->execute([$runId]);
            $count++;
        }
        return $count;
    }

    /** @return array<string, mixed>|null */
    public function validationForRun(int $runId): ?array
    {
        $file = $this->fileForRun($runId, self::KIND);
        if ($file === null || $file['bytes'] === null) {
            return null;
        }
        $report = json_decode($file['bytes'], true);
        if (!is_array($report) || ($report['schema'] ?? '') !== FixtureValidation::VERSION || !is_array($report['checks'] ?? null)) {
            return null;
        }
        return $report;
    }

    /** @return array<string, mixed>|null */
    private function input(int $runId): ?array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT r.public_id, e.local_date FROM runs r JOIN editions e ON e.id = r.edition_id WHERE r.id = ?');
        $stmt->execute([$runId]);
        $run = $stmt->fetch();
        if ($run === false) {
            return null;
        }

        $media = [];
        foreach (FixtureValidation::MEDIA as $key => $expected) {
            $media[$key] = $this->fileForRun($runId, $expected['kind']);
        }

        $stmt = $pdo->prepare('SELECT id, script_json FROM scripts WHERE run_id = ? ORDER BY version DESC LIMIT 1');
        $stmt->execute([$runId]);
        $script = $stmt->fetch();
        $lines = [];
        $chapters = [];
        if ($script !== false) {
            $json = json_decode((string) $script['script_json'], true);
            if (is_array($json) && is_array($json['chapters'] ?? null)) {
                $chapters = array_values(array_filter($json['chapters'], 'is_array'));
            }
            $stmt = $pdo->prepare('SELECT segment_key, chapter_key, speaker, display_text, claim_ids_json FROM segments WHERE script_id = ? ORDER BY position ASC, id ASC');
            $stmt->execute([$script['id']]);
            foreach ($stmt->fetchAll() as $segment) {
                $claims = json_decode((string) ($segment['claim_ids_json'] ?? '[]'), true);
                $lines[] = [
                    'segment_id' => (string) $segment['segment_key'],
                    'chapter_id' => (string) $segment['chapter_key'],
                    'speaker_id' => (string) $segment['speaker'],
                    'text' => (string) $segment['display_text'],
                    'claim_ids' => is_array($claims) ? array_values(array_map('strval', $claims)) : [],
                ];
            }
        }

        $stmt = $pdo->prepare(
            'SELECT c.external_claim_key, c.text, c.classification, a.canonical_url, a.metadata_json
             FROM claims c
             LEFT JOIN claim_sources cs ON cs.claim_id = c.id
             LEFT JOIN articles a ON a.id = cs.article_id
             WHERE c.run_id = ?
             ORDER BY c.id, a.id'
        );
        $stmt->execute([$runId]);
        $claims = [];
        foreach ($stmt->fetchAll() as $row) {
            $key = (string) $row['external_claim_key'];
            $claims[$key] ??= ['fixture' => $row['classification'] === 'fixture', 'text' => (string) $row['text'], 'sources' => []];
            if ($row['canonical_url'] !== null) {
                $meta = json_decode((string) ($row['metadata_json'] ?? ''), true);
                $claims[$key]['sources'][] = ['url' => (string) $row['canonical_url'], 'fixture' => is_array($meta) && !empty($meta['fixture'])];
            }
        }

        return [
            'run' => (string) $run['public_id'],
            'local_date' => (string) $run['local_date'],
            'manifest' => $this->fileForRun($runId, PackageService::KIND),
            'media' => $media,
            'script' => $lines,
            'script_chapters' => $chapters,
            'claims' => $claims,
        ];
    }

    /** @return array{id:int,kind:string,mime:string,sha256:string,byte_size:int,bytes:?string}|null */
    private function fileForRun(int $runId, string $kind): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id, a.kind, a.mime, a.sha256, a.byte_size, a.relative_path
             FROM artifact_refs r
             JOIN artifacts a ON a.id = r.artifact_id
             WHERE r.owner_type = 'run' AND r.owner_id = ? AND r.role = ? AND a.kind = ?
             ORDER BY a.id DESC
             LIMIT 1"
        );
        $stmt->execute([$runId, $kind, $kind]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        try {
            $path = $this->store->resolve((string) $row['relative_path']);
            $bytes = is_file($path) ? file_get_contents($path) : false;
        } catch (\Throwable) {
            $bytes = false;
        }
        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'mime' => (string) $row['mime'],
            'sha256' => (string) $row['sha256'],
            'byte_size' => (int) $row['byte_size'],
            'bytes' => is_string($bytes) ? $bytes : null,
        ];
    }

    /** @param array<string, mixed> $report */
    private function storeReport(int $runId, array $report): int
    {
        $pdo = $this->db->pdo();
        $bytes = FixturePackage::encode($report);
        $sha = hash('sha256', $bytes);
        $relative = $this->store->kindArtifactRelative(self::KIND, $sha, 'json');
        $existing = $pdo->prepare('SELECT id, kind FROM artifacts WHERE relative_path = ?');
        $existing->execute([$relative]);
        $row = $existing->fetch();
        if ($row !== false && $row['kind'] !== self::KIND) {
            throw new \RuntimeException('Fixture validation path is used by another artifact kind.');
        }
        $this->store->writeAtomic($relative, $bytes);
        if ($row !== false) {
            $id = (int) $row['id'];
        } else {
            $pdo->prepare(
                'INSERT INTO artifacts (kind, relative_path, mime, byte_size, sha256, input_hash, meta_json, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                self::KIND,
                $relative,
                'application/json',
                strlen($bytes),
                $sha,
                hash('sha256', FixtureValidation::VERSION . '|' . $sha),
                json_encode([
                    'fixture' => true,
                    'passed' => $report['passed'],
                    'note' => 'Fixture test report. Does not make anything publishable.',
                ], JSON_UNESCAPED_SLASHES),
                'ready',
                $this->db->now(),
            ]);
            $id = (int) $pdo->lastInsertId();
        }
        $pdo->prepare("DELETE FROM artifact_refs WHERE owner_type = 'run' AND owner_id = ? AND role = ? AND artifact_id <> ?")
            ->execute([$runId, self::KIND, $id]);
        $pdo->prepare("INSERT IGNORE INTO artifact_refs (artifact_id, owner_type, owner_id, role) VALUES (?, 'run', ?, ?)")
            ->execute([$id, $runId, self::KIND]);
        return $id;
    }
}
