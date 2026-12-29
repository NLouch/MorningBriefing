<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Research\ResearchPacket;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;

final class ResearchService
{
    public function __construct(
        private readonly Database $db,
        private readonly AdapterFactory $adapters,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $unit
     * @return array{state:string,progress?:array<string,mixed>,error?:string}
     */
    public function research(array $unit): array
    {
        if (!$this->adapters->useFixtures()) {
            return [
                'state' => 'blocked',
                'error' => 'research_paid_blocked',
                'progress' => ['note' => 'Live research stays blocked until credentials, a chosen model, budget and setup confirmation exist. No paid call was made.'],
            ];
        }

        $runId = (int) $unit['run_id'];
        $stories = $this->includedStories($runId);
        $written = 0;
        foreach ($stories as $story) {
            $packet = $this->fixturePacket($story);
            $allowed = array_map(static fn (array $article): string => (string) $article['canonical_url'], $story['articles']);
            $errors = ResearchPacket::errors($packet, $allowed);
            if ($errors !== []) {
                return [
                    'state' => 'failed',
                    'error' => 'research_invalid',
                    'progress' => ['note' => 'A fixture research packet failed validation. No script was written.'],
                ];
            }
            $this->store($runId, (int) $story['id'], $packet);
            $written++;
        }

        return [
            'state' => 'succeeded',
            'progress' => [
                'researched' => $written,
                'fixture' => true,
                'note' => $written === 0
                    ? 'No included stories were available to research. Script and publication stay blocked.'
                    : 'Fixture research packets are stored from the supplied source text only. They are synthetic test material, not news. A fixture script, fixture audio and fixture artwork can follow. Packaging and publication stay blocked.',
            ],
        ];
    }

    public function requeueBlocked(): int
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->query(
            "SELECT r.id
             FROM runs r
             JOIN stage_runs s ON s.run_id = r.id AND s.stage_key = 'research'
             WHERE r.state = 'failed' AND r.error_code = 'blocked_research' AND s.state = 'blocked'"
        )->fetchAll();
        $count = 0;
        foreach ($rows as $row) {
            $runId = (int) $row['id'];
            $pdo->prepare(
                "UPDATE stage_runs
                 SET state = 'pending', error_code = NULL, error_summary = NULL, finished_at = NULL, lease_until = NULL
                 WHERE run_id = ? AND stage_key = 'research' AND state = 'blocked'"
            )->execute([$runId]);
            $pdo->prepare(
                "UPDATE runs
                 SET state = 'queued', error_code = NULL, error_summary = NULL, completed_at = NULL, current_stage = 'research'
                 WHERE id = ?"
            )->execute([$runId]);
            $count++;
        }
        return $count;
    }

    /** @return array<int, list<array<string, mixed>>> */
    public function claimsByStory(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.*, cs.article_id, a.canonical_url, a.publisher
             FROM claims c
             LEFT JOIN claim_sources cs ON cs.claim_id = c.id
             LEFT JOIN articles a ON a.id = cs.article_id
             WHERE c.run_id = ?
             ORDER BY c.id ASC'
        );
        $stmt->execute([$runId]);
        $grouped = [];
        foreach ($stmt->fetchAll() as $row) {
            $storyId = (int) $row['story_id'];
            $claimId = (int) $row['id'];
            if (!isset($grouped[$storyId][$claimId])) {
                $grouped[$storyId][$claimId] = [
                    'text' => $row['text'],
                    'classification' => $row['classification'],
                    'status' => $row['status'],
                    'qualification' => $row['qualification'],
                    'sources' => [],
                ];
            }
            if (!empty($row['canonical_url'])) {
                $grouped[$storyId][$claimId]['sources'][] = [
                    'url' => $row['canonical_url'],
                    'publisher' => $row['publisher'],
                ];
            }
        }
        $out = [];
        foreach ($grouped as $storyId => $claims) {
            $out[$storyId] = array_values($claims);
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function includedStories(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT st.id, st.public_id, st.canonical_title, st.summary, sel.classification
             FROM selections sel
             JOIN stories st ON st.id = sel.story_id
             WHERE sel.run_id = ? AND sel.included = 1
             ORDER BY sel.`rank` ASC, sel.id ASC'
        );
        $stmt->execute([$runId]);
        $stories = $stmt->fetchAll();
        foreach ($stories as &$story) {
            $articles = $this->db->pdo()->prepare(
                'SELECT a.id, a.canonical_url, a.title, a.publisher, a.published_at, a.retrieved_at, a.allowed_excerpt
                 FROM story_articles sa
                 JOIN articles a ON a.id = sa.article_id
                 WHERE sa.story_id = ?
                 ORDER BY a.id ASC'
            );
            $articles->execute([(int) $story['id']]);
            $story['articles'] = $articles->fetchAll();
        }
        unset($story);
        return $stories;
    }

    /**
     * @param array<string, mixed> $story
     * @return array<string, mixed>
     */
    private function fixturePacket(array $story): array
    {
        $sources = [];
        $claims = [];
        foreach ($story['articles'] as $index => $article) {
            $sourceId = 'src-' . (int) $article['id'];
            $excerpt = trim((string) ($article['allowed_excerpt'] ?? ''));
            $sources[] = [
                'source_id' => $sourceId,
                'canonical_url' => (string) $article['canonical_url'],
                'publisher' => (string) ($article['publisher'] ?? ''),
                'headline' => (string) $article['title'],
                'published_at' => $article['published_at'],
                'retrieved_at' => $article['retrieved_at'],
                'source_type' => 'fixture',
                'evidence_note' => $excerpt !== '' ? $excerpt : (string) $article['title'],
            ];
            $claims[] = [
                'claim_id' => (string) $story['public_id'] . '-' . ($index + 1),
                'assertion' => 'Fixture source states: ' . (string) $article['title'] . ($excerpt !== '' ? ' — ' . $excerpt : ''),
                'classification' => 'fixture',
                'status' => 'supported',
                'source_ids' => [$sourceId],
                'conflicting_source_ids' => [],
                'qualification' => 'Synthetic fixture material. Not news and not a verified fact. Source text is stored as data only.',
                'as_of' => $this->clock->nowUtc()->format('Y-m-d H:i:s'),
            ];
        }

        return [
            'schema' => ResearchPacket::SCHEMA,
            'story_id' => (string) $story['public_id'],
            'headline' => (string) $story['canonical_title'],
            'synopsis' => 'Fixture research packet built only from the stored source titles and excerpts. Not news.',
            'classification' => (string) $story['classification'],
            'sources' => $sources,
            'claims' => $claims,
            'unknowns' => ['Live corroboration was not requested. This packet cannot support publication.'],
            'fixture' => true,
        ];
    }

    /** @param array<string, mixed> $packet */
    private function store(int $runId, int $storyId, array $packet): void
    {
        $pdo = $this->db->pdo();
        $existing = $pdo->prepare('SELECT id FROM research_packets WHERE run_id = ? AND story_id = ?');
        $existing->execute([$runId, $storyId]);
        if ($existing->fetchColumn()) {
            return;
        }
        $now = $this->db->now();
        $pdo->prepare(
            'INSERT INTO research_packets (run_id, story_id, schema_version, adapter_identity, validation_status, packet_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $runId,
            $storyId,
            ResearchPacket::SCHEMA,
            'fixture:research',
            'valid',
            json_encode($packet, JSON_UNESCAPED_SLASHES),
            $now,
        ]);

        $articleIds = [];
        foreach ($packet['sources'] as $source) {
            $lookup = $pdo->prepare('SELECT id FROM articles WHERE canonical_url = ?');
            $lookup->execute([(string) $source['canonical_url']]);
            $articleIds[(string) $source['source_id']] = (int) $lookup->fetchColumn();
        }
        foreach ($packet['claims'] as $claim) {
            $pdo->prepare(
                'INSERT INTO claims (story_id, run_id, external_claim_key, text, classification, status, as_of, qualification, confidence_note, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $storyId,
                $runId,
                (string) $claim['claim_id'],
                (string) $claim['assertion'],
                (string) $claim['classification'],
                (string) $claim['status'],
                $now,
                (string) $claim['qualification'],
                'Fixture packet. Publication remains disabled.',
                $now,
            ]);
            $claimId = (int) $pdo->lastInsertId();
            foreach ($claim['source_ids'] as $sourceId) {
                $articleId = $articleIds[(string) $sourceId] ?? 0;
                if ($articleId < 1) {
                    continue;
                }
                $pdo->prepare(
                    'INSERT INTO claim_sources (claim_id, article_id, relationship, evidence_note) VALUES (?, ?, ?, ?)'
                )->execute([$claimId, $articleId, 'supports', 'Supplied fixture source.']);
            }
        }
    }
}
