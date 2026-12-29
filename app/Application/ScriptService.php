<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Script\ScriptDraft;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Database;

final class ScriptService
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
    public function script(array $unit): array
    {
        if (!$this->adapters->useFixtures()) {
            return [
                'state' => 'blocked',
                'error' => 'script_paid_blocked',
                'progress' => ['note' => 'Live script stays blocked until credentials, a chosen model, budget and setup confirmation exist. No paid call was made.'],
            ];
        }

        $runId = (int) $unit['run_id'];
        $existing = $this->db->pdo()->prepare('SELECT id FROM scripts WHERE run_id = ? ORDER BY version DESC LIMIT 1');
        $existing->execute([$runId]);
        if ($existing->fetchColumn()) {
            return [
                'state' => 'succeeded',
                'progress' => ['segments' => $this->segmentCount($runId), 'fixture' => true, 'note' => 'The stored fixture script was reused. Fixture audio, artwork, packaging and validation can follow. Fixture material is never published.'],
            ];
        }

        $claims = $this->claimsForRun($runId);
        $draft = $this->fixtureDraft($runId, $claims);
        $allowed = array_map(static fn (array $claim): string => (string) $claim['external_claim_key'], $claims);
        $errors = ScriptDraft::errors($draft, $allowed);
        if ($errors !== []) {
            return [
                'state' => 'failed',
                'error' => 'script_invalid',
                'progress' => ['note' => 'A fixture script failed validation. No audio was created.'],
            ];
        }
        $this->store($runId, $draft);

        return [
            'state' => 'succeeded',
            'progress' => [
                'segments' => count($draft['segments']),
                'fixture' => true,
                'note' => 'A fixture script was stored from the research claims only. It is synthetic test material, not a programme. Fixture audio, artwork, packaging and validation can follow. Fixture material is never published.',
            ],
        ];
    }

    public function requeueBlocked(): int
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->query(
            "SELECT r.id
             FROM runs r
             JOIN stage_runs s ON s.run_id = r.id AND s.stage_key = 'script'
             WHERE r.state = 'failed' AND r.error_code = 'blocked_script' AND s.state = 'blocked'"
        )->fetchAll();
        $count = 0;
        foreach ($rows as $row) {
            $runId = (int) $row['id'];
            $pdo->prepare(
                "UPDATE stage_runs
                 SET state = 'pending', error_code = NULL, error_summary = NULL, finished_at = NULL, lease_until = NULL
                 WHERE run_id = ? AND stage_key = 'script' AND state = 'blocked'"
            )->execute([$runId]);
            $pdo->prepare(
                "UPDATE runs
                 SET state = 'queued', error_code = NULL, error_summary = NULL, completed_at = NULL, current_stage = 'script'
                 WHERE id = ?"
            )->execute([$runId]);
            $count++;
        }
        return $count;
    }

    /** @return array<string, mixed>|null */
    public function latestForRun(int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT script_json FROM scripts WHERE run_id = ? ORDER BY version DESC LIMIT 1');
        $stmt->execute([$runId]);
        $json = $stmt->fetchColumn();
        if (!is_string($json) || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param list<array<string, mixed>> $claims
     * @return array<string, mixed>
     */
    private function fixtureDraft(int $runId, array $claims): array
    {
        $date = $this->localDate($runId);
        $chapters = [[
            'chapter_id' => 'intro',
            'title' => 'Opening',
            'story_id' => null,
            'order' => 1,
            'description' => 'Fixture opening. Not a published programme.',
        ]];
        $segments = [
            $this->segment('intro-1', 'intro', 'A', 'This is a fixture briefing for ' . $date . '. It is synthetic test material, not news.', []),
            $this->segment('intro-2', 'intro', 'B', 'The lines that follow only repeat claims already stored for this run.', []),
        ];

        $byStory = [];
        foreach ($claims as $claim) {
            $byStory[(int) $claim['story_id']][] = $claim;
        }
        $order = 2;
        $stories = $this->includedStories($runId);
        foreach ($stories as $story) {
            $storyId = (int) $story['id'];
            $chapterId = 'story-' . $storyId;
            $chapters[] = [
                'chapter_id' => $chapterId,
                'title' => (string) $story['canonical_title'],
                'story_id' => (string) $story['public_id'],
                'order' => $order,
                'description' => 'Fixture chapter built from stored claims.',
            ];
            $storyClaims = $byStory[$storyId] ?? [];
            if ($storyClaims === []) {
                $segments[] = $this->segment($chapterId . '-1', $chapterId, 'A', 'No stored claims were available for this fixture story.', []);
            } else {
                $speaker = 'A';
                foreach ($storyClaims as $index => $claim) {
                    $segments[] = $this->segment(
                        $chapterId . '-' . ($index + 1),
                        $chapterId,
                        $speaker,
                        'According to the stored fixture claim: ' . (string) $claim['text'],
                        [(string) $claim['external_claim_key']],
                    );
                    $speaker = $speaker === 'A' ? 'B' : 'A';
                }
            }
            $order++;
        }

        $chapters[] = [
            'chapter_id' => 'outro',
            'title' => 'Close',
            'story_id' => null,
            'order' => $order,
            'description' => 'Fixture close. Not a published programme.',
        ];
        $segments[] = $this->segment('outro-1', 'outro', 'A', 'That is the end of this fixture briefing. Nothing here is published.', []);

        return [
            'schema' => ScriptDraft::SCHEMA,
            'title' => 'Fixture briefing ' . $date,
            'local_date' => $date,
            'speakers' => [
                ['id' => 'A', 'display_name' => 'Presenter A'],
                ['id' => 'B', 'display_name' => 'Presenter B'],
            ],
            'chapters' => $chapters,
            'segments' => $segments,
            'fixture' => true,
        ];
    }

    /**
     * @param list<string> $claimIds
     * @return array<string, mixed>
     */
    private function segment(string $id, string $chapterId, string $speaker, string $text, array $claimIds): array
    {
        $words = max(1, str_word_count($text));
        return [
            'segment_id' => $id,
            'chapter_id' => $chapterId,
            'speaker_id' => $speaker,
            'display_text' => $text,
            'spoken_text' => $text,
            'claim_ids' => $claimIds,
            'estimated_seconds' => max(3, (int) ceil($words / 2.5)),
        ];
    }

    /** @param array<string, mixed> $draft */
    private function store(int $runId, array $draft): void
    {
        $json = json_encode($draft, JSON_UNESCAPED_SLASHES);
        $now = $this->db->now();
        $this->db->pdo()->prepare(
            'INSERT INTO scripts (run_id, version, status, model, prompt_version, schema_version, content_hash, script_json, created_at)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $runId,
            'draft',
            'fixture',
            'fixture-script-v1',
            ScriptDraft::SCHEMA,
            hash('sha256', (string) $json),
            $json,
            $now,
        ]);
        $scriptId = (int) $this->db->pdo()->lastInsertId();
        $position = 1;
        foreach ($draft['segments'] as $segment) {
            $this->db->pdo()->prepare(
                'INSERT INTO segments (script_id, chapter_key, segment_key, speaker, position, display_text, spoken_text, claim_ids_json, estimated_ms, content_hash, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $scriptId,
                (string) $segment['chapter_id'],
                (string) $segment['segment_id'],
                (string) $segment['speaker_id'],
                $position++,
                (string) $segment['display_text'],
                (string) $segment['spoken_text'],
                json_encode($segment['claim_ids'], JSON_UNESCAPED_SLASHES),
                ((int) $segment['estimated_seconds']) * 1000,
                hash('sha256', (string) $segment['spoken_text']),
                'draft',
            ]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function claimsForRun(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT story_id, external_claim_key, text FROM claims WHERE run_id = ? ORDER BY id ASC'
        );
        $stmt->execute([$runId]);
        return $stmt->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    private function includedStories(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT st.id, st.public_id, st.canonical_title
             FROM selections sel
             JOIN stories st ON st.id = sel.story_id
             WHERE sel.run_id = ? AND sel.included = 1
             ORDER BY sel.`rank` ASC, sel.id ASC'
        );
        $stmt->execute([$runId]);
        return $stmt->fetchAll();
    }

    private function localDate(int $runId): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT e.local_date FROM runs r JOIN editions e ON e.id = r.edition_id WHERE r.id = ?');
        $stmt->execute([$runId]);
        $date = $stmt->fetchColumn();
        return is_string($date) && $date !== '' ? $date : 'unknown date';
    }

    private function segmentCount(int $runId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ?'
        );
        $stmt->execute([$runId]);
        return (int) $stmt->fetchColumn();
    }
}
