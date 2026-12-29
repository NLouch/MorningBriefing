<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Audio\FixtureJoin;
use MorningBrief\Domain\Package\FixturePackage;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;

final class PackageService
{
    public const KIND = 'fixture_package';
    public const TRANSCRIPT_KIND = 'fixture_transcript';

    private const MIMES = [
        self::KIND => 'application/json',
        self::TRANSCRIPT_KIND => 'text/plain',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly AdapterFactory $adapters,
        private readonly FileStore $store,
        private readonly SynthesiseService $synthesise,
        private readonly AssembleService $assemble,
        private readonly ArtworkService $artwork,
    ) {
    }

    /**
     * @param array<string, mixed> $unit
     * @return array{state:string,progress?:array<string,mixed>,error?:string}
     */
    public function package(array $unit): array
    {
        if (!$this->adapters->useFixtures()) {
            return [
                'state' => 'blocked',
                'error' => 'package_unverified',
                'progress' => ['note' => 'Live packaging stays blocked until validated audio, artwork and transcript artifacts exist. No paid call was made.'],
            ];
        }

        $runId = (int) $unit['run_id'];
        $existing = $this->packageForRun($runId);
        if ($existing !== null) {
            return $this->succeeded($existing, 'The stored fixture package was reused. It is labelled test material. Fixture validation can follow. Fixture material is never published.');
        }

        $assembly = $this->assemble->assemblyForRun($runId);
        if ($assembly === null) {
            return $this->failed('package_no_assembly', 'No stored fixture assembly was available.');
        }
        $artwork = $this->artwork->artworkForRun($runId);
        if ($artwork === null) {
            return $this->failed('package_no_artwork', 'No stored fixture cover was available.');
        }

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT r.public_id, e.local_date, s.id AS script_id, s.script_json, s.content_hash, s.version
             FROM runs r
             JOIN editions e ON e.id = r.edition_id
             JOIN scripts s ON s.run_id = r.id
             WHERE r.id = ?
             ORDER BY s.version DESC
             LIMIT 1'
        );
        $stmt->execute([$runId]);
        $run = $stmt->fetch();
        if ($run === false) {
            return $this->failed('package_no_script', 'No stored fixture script was available.');
        }
        $script = json_decode((string) $run['script_json'], true);
        if (!is_array($script)) {
            return $this->failed('package_no_script', 'The stored fixture script could not be read.');
        }

        $stmt = $pdo->prepare(
            'SELECT segment_key, chapter_key, speaker, display_text, claim_ids_json, clip_artifact_id
             FROM segments WHERE script_id = ? ORDER BY position ASC, id ASC'
        );
        $stmt->execute([$run['script_id']]);
        $segments = $stmt->fetchAll();
        if ($segments === []) {
            return $this->failed('package_no_script', 'The stored fixture script has no lines.');
        }

        try {
            $audio = $this->input($assembly);
            $cover = $this->input($artwork);
        } catch (\Throwable) {
            return $this->failed('package_input_mismatch', 'The stored fixture audio or cover no longer matches its recorded checksum.');
        }

        $lines = [];
        foreach ($segments as $segment) {
            $clip = empty($segment['clip_artifact_id']) ? null : $this->synthesise->fixtureClip((int) $segment['clip_artifact_id']);
            try {
                if ($clip === null) {
                    throw new \RuntimeException('Missing clip.');
                }
                $clipDuration = FixtureJoin::durationMs((string) file_get_contents((string) $clip['path']));
            } catch (\Throwable) {
                return $this->failed('package_missing_clip', 'A script line has no readable fixture clip.');
            }
            $claims = json_decode((string) ($segment['claim_ids_json'] ?? '[]'), true);
            $lines[] = [
                'segment_id' => (string) $segment['segment_key'],
                'chapter_id' => (string) $segment['chapter_key'],
                'speaker_id' => (string) $segment['speaker'],
                'text' => (string) $segment['display_text'],
                'claim_ids' => is_array($claims) ? array_values(array_map('strval', $claims)) : [],
                'duration_ms' => $clipDuration,
            ];
        }

        try {
            $totalMs = FixtureJoin::durationMs((string) file_get_contents((string) $assembly['path']));
            $scriptChapters = is_array($script['chapters'] ?? null) ? array_values(array_filter($script['chapters'], 'is_array')) : [];
            $timeline = FixturePackage::timeline($lines, $scriptChapters, $totalMs);
        } catch (\Throwable) {
            return $this->failed('package_timeline_mismatch', 'The fixture clips do not line up with the joined audio.');
        }

        $localDate = (string) $run['local_date'];
        try {
            $transcriptBytes = FixturePackage::transcript($timeline['lines'], $localDate);
            $transcriptId = $this->storeFile(self::TRANSCRIPT_KIND, $transcriptBytes, 'txt', [
                'fixture' => true,
                'lines' => count($timeline['lines']),
                'note' => 'Synthetic fixture transcript. Not a published programme.',
            ]);
            $manifest = [
                'schema' => FixturePackage::VERSION,
                'fixture' => true,
                'publishable' => false,
                'note' => 'Labelled fixture test bundle. The audio is WAV tones and was not encoded to MP3. This is not production packaging.',
                'run' => (string) $run['public_id'],
                'local_date' => $localDate,
                'title' => (string) ($script['title'] ?? 'Fixture briefing ' . $localDate),
                'script' => ['version' => (int) $run['version'], 'content_hash' => (string) $run['content_hash']],
                'audio' => $audio + ['duration_ms' => $totalMs],
                'artwork' => $cover + ['width' => (int) $artwork['width'], 'height' => (int) $artwork['height']],
                'transcript' => [
                    'artifact_id' => $transcriptId,
                    'kind' => self::TRANSCRIPT_KIND,
                    'mime' => self::MIMES[self::TRANSCRIPT_KIND],
                    'sha256' => hash('sha256', $transcriptBytes),
                    'byte_size' => strlen($transcriptBytes),
                ],
                'duration_ms' => $totalMs,
                'gap_ms' => $timeline['gap_ms'],
                'chapters' => $timeline['chapters'],
                'lines' => $timeline['lines'],
            ];
            $packageId = $this->storeFile(self::KIND, FixturePackage::encode($manifest), 'json', [
                'fixture' => true,
                'chapters' => count($timeline['chapters']),
                'lines' => count($timeline['lines']),
                'note' => 'Synthetic fixture package. Not a published programme.',
            ]);
            $this->attach($runId, self::TRANSCRIPT_KIND, $transcriptId);
            $this->attach($runId, self::KIND, $packageId);
        } catch (\Throwable) {
            return $this->failed('package_store_failed', 'The fixture package could not be stored.');
        }

        $stored = $this->packageForRun($runId);
        if ($stored === null) {
            return $this->failed('package_store_failed', 'The fixture package could not be stored.');
        }
        return $this->succeeded($stored, 'A labelled fixture package now references the fixture audio, cover, transcript and chapter timings. Fixture validation can follow. Fixture material is never published.');
    }

    public function requeueBlocked(): int
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->query(
            "SELECT r.id
             FROM runs r
             JOIN stage_runs s ON s.run_id = r.id AND s.stage_key = 'package'
             WHERE r.state = 'failed'
               AND r.error_code IN ('blocked_package', 'package_unverified')
               AND s.state = 'blocked'"
        )->fetchAll();
        $count = 0;
        foreach ($rows as $row) {
            $runId = (int) $row['id'];
            $pdo->prepare(
                "UPDATE stage_runs
                 SET state = 'pending', error_code = NULL, error_summary = NULL, finished_at = NULL, lease_until = NULL
                 WHERE run_id = ? AND stage_key = 'package' AND state = 'blocked'"
            )->execute([$runId]);
            $pdo->prepare(
                "UPDATE runs
                 SET state = 'queued', error_code = NULL, error_summary = NULL, completed_at = NULL, current_stage = 'package'
                 WHERE id = ?"
            )->execute([$runId]);
            $count++;
        }
        return $count;
    }

    /**
     * The stored bundle, only while every artifact it references is still attached to the run.
     *
     * @return array<string, mixed>|null
     */
    public function packageForRun(int $runId): ?array
    {
        $row = $this->forRun($runId, self::KIND);
        if ($row === null) {
            return null;
        }
        $manifest = json_decode((string) file_get_contents((string) $row['path']), true);
        if (!is_array($manifest) || ($manifest['schema'] ?? '') !== FixturePackage::VERSION || empty($manifest['fixture'])) {
            return null;
        }
        $inputs = [
            'audio' => $this->assemble->assemblyForRun($runId),
            'artwork' => $this->artwork->artworkForRun($runId),
            'transcript' => $this->forRun($runId, self::TRANSCRIPT_KIND),
        ];
        foreach ($inputs as $key => $input) {
            if ($input === null || (int) $input['id'] !== (int) ($manifest[$key]['artifact_id'] ?? 0)) {
                return null;
            }
        }
        $row['manifest'] = $manifest;
        $row['transcript_id'] = (int) $inputs['transcript']['id'];
        return $row;
    }

    /** @return array<string, mixed>|null */
    public function fixtureArtifact(int $artifactId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id, a.relative_path, a.mime, a.kind
             FROM artifacts a
             JOIN artifact_refs r ON r.artifact_id = a.id AND r.role = a.kind
             WHERE a.id = ? AND a.kind IN (?, ?) AND r.owner_type = 'run'
             LIMIT 1"
        );
        $stmt->execute([$artifactId, self::KIND, self::TRANSCRIPT_KIND]);
        $row = $this->resolved($stmt->fetch());
        if ($row === null || $row['mime'] !== self::MIMES[$row['kind']]) {
            return null;
        }
        return $row;
    }

    /** @return array<string, mixed>|null */
    private function forRun(int $runId, string $kind): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id, a.relative_path, a.mime, a.kind
             FROM artifact_refs r
             JOIN artifacts a ON a.id = r.artifact_id
             WHERE r.owner_type = 'run' AND r.owner_id = ? AND r.role = ? AND a.kind = ?
             ORDER BY a.id DESC
             LIMIT 1"
        );
        $stmt->execute([$runId, $kind, $kind]);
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
        return $row;
    }

    /**
     * @param array<string, mixed> $artifact
     * @return array<string, mixed>
     */
    private function input(array $artifact): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, kind, mime, sha256, byte_size FROM artifacts WHERE id = ?');
        $stmt->execute([$artifact['id']]);
        $row = $stmt->fetch();
        if ($row === false || !hash_equals((string) $row['sha256'], (string) hash_file('sha256', (string) $artifact['path']))) {
            throw new \RuntimeException('Fixture input checksum mismatch.');
        }
        return [
            'artifact_id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'mime' => (string) $row['mime'],
            'sha256' => (string) $row['sha256'],
            'byte_size' => (int) $row['byte_size'],
        ];
    }

    /** @param array<string, mixed> $meta */
    private function storeFile(string $kind, string $bytes, string $ext, array $meta): int
    {
        $pdo = $this->db->pdo();
        $sha = hash('sha256', $bytes);
        $relative = $this->store->kindArtifactRelative($kind, $sha, $ext);
        $existing = $pdo->prepare('SELECT id, kind FROM artifacts WHERE relative_path = ?');
        $existing->execute([$relative]);
        $row = $existing->fetch();
        if ($row !== false && $row['kind'] !== $kind) {
            throw new \RuntimeException('Fixture package path is used by another artifact kind.');
        }
        $this->store->writeAtomic($relative, $bytes);
        if ($row !== false) {
            return (int) $row['id'];
        }
        $now = $this->db->now();
        $pdo->prepare(
            'INSERT INTO artifacts (kind, relative_path, mime, byte_size, sha256, input_hash, meta_json, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $kind,
            $relative,
            self::MIMES[$kind],
            strlen($bytes),
            $sha,
            hash('sha256', FixturePackage::VERSION . '|' . $kind . '|' . $sha),
            json_encode($meta, JSON_UNESCAPED_SLASHES),
            'ready',
            $now,
        ]);
        return (int) $pdo->lastInsertId();
    }

    private function attach(int $runId, string $role, int $artifactId): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("DELETE FROM artifact_refs WHERE owner_type = 'run' AND owner_id = ? AND role = ? AND artifact_id <> ?")
            ->execute([$runId, $role, $artifactId]);
        $pdo->prepare("INSERT IGNORE INTO artifact_refs (artifact_id, owner_type, owner_id, role) VALUES (?, 'run', ?, ?)")
            ->execute([$artifactId, $runId, $role]);
    }

    /** @param array<string, mixed> $package @return array{state:string,progress:array<string,mixed>} */
    private function succeeded(array $package, string $note): array
    {
        return [
            'state' => 'succeeded',
            'progress' => [
                'package_artifact_id' => (int) $package['id'],
                'transcript_artifact_id' => (int) $package['transcript_id'],
                'chapters' => count($package['manifest']['chapters'] ?? []),
                'transcript_lines' => count($package['manifest']['lines'] ?? []),
                'fixture' => true,
                'note' => $note,
            ],
        ];
    }

    /** @return array{state:string,error:string,progress:array<string,mixed>} */
    private function failed(string $error, string $reason): array
    {
        return ['state' => 'failed', 'error' => $error, 'progress' => ['note' => $reason . ' No package was written.']];
    }
}
