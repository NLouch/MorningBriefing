<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Editorial\ArticleWindow;
use MorningBrief\Domain\Editorial\Clustering;
use MorningBrief\Domain\Editorial\Exclusions;
use MorningBrief\Domain\Editorial\Ranking;
use MorningBrief\Domain\Editorial\TopicMatcher;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Uuid;

final class SelectionService
{
    public const RANKING_VERSION = 'ranking-v1';
    public const MAX_LIVE_CANDIDATES = 150;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly Clustering $clustering = new Clustering(),
        private readonly Ranking $ranking = new Ranking(),
        private readonly TopicMatcher $topics = new TopicMatcher(),
        private readonly Exclusions $exclusions = new Exclusions(),
        private readonly ArticleWindow $window = new ArticleWindow(),
    ) {
    }

    /**
     * @param array<string, mixed> $unit
     * @return array{state:string,progress:array<string,mixed>}
     */
    public function select(array $unit): array
    {
        $runId = (int) $unit['run_id'];
        $existing = $this->db->pdo()->prepare('SELECT COUNT(*) FROM selections WHERE run_id = ?');
        $existing->execute([$runId]);
        $already = (int) $existing->fetchColumn();
        if ($already > 0) {
            return ['state' => 'succeeded', 'progress' => ['note' => 'Selection already stored for this run.', 'clusters' => $already]];
        }

        $edition = $this->editionForRun($runId);
        $lookback = $this->settings->get('lookback') ?? [];
        $window = $this->window->resolve(
            new \DateTimeImmutable((string) $edition['cutoff_at'], new \DateTimeZone('UTC')),
            $this->lastSuccessfulCutoff(),
            (int) ($lookback['first_run_hours'] ?? 24),
            (int) ($lookback['catch_up_cap_hours'] ?? 72),
        );
        $feedMode = (string) $edition['feed_mode'];
        $live = $feedMode === FeedMode::LIVE_FEEDS;
        $articles = $this->candidateArticles($window['start'], $window['cutoff'], $feedMode);
        if ($live) {
            $articles = array_slice($articles, -self::MAX_LIVE_CANDIDATES);
        }
        $sourceTopics = $live ? $this->settings->sourceTopics() : [];
        $rules = $this->settings->exclusions();
        $eligible = [];
        foreach ($articles as $article) {
            $meta = json_decode((string) ($article['metadata_json'] ?? '{}'), true) ?: [];
            if (!empty($meta['date_unverified'])) {
                continue;
            }
            $blocked = $this->exclusions->evaluate($article['title'] . ' ' . ($article['allowed_excerpt'] ?? ''), $rules);
            if ($blocked['blocked']) {
                continue;
            }
            $eligible[] = $article;
        }

        $clusters = $this->clustering->cluster($eligible);
        if ($live) {
            foreach ($clusters as &$cluster) {
                // Keep live stories apart from fixture stories with the same headline.
                $cluster['fingerprint'] = hash('sha256', FeedMode::LIVE_FEEDS . ':' . $cluster['fingerprint']);
                $mapped = [];
                foreach ($cluster['articles'] as $article) {
                    foreach ($sourceTopics[(int) ($article['source_id'] ?? 0)] ?? [] as $topicId) {
                        $mapped[$topicId] = true;
                    }
                }
                $cluster['mapped_topic_ids'] = array_keys($mapped);
            }
            unset($cluster);
        }
        $topicRows = $this->settings->topics();
        $format = $this->settings->get('format') ?? [];
        $budgetSeconds = $this->timeBudgetSeconds($format);
        $scored = [];
        foreach ($clusters as $cluster) {
            $story = $this->persistStory($cluster, $runId, $topicRows);
            $score = $this->scoreCluster($cluster, $story, $topicRows, $window['cutoff']);
            $scored[] = $score + ['story' => $story, 'cluster' => $cluster];
        }
        usort($scored, function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];
            if ($cmp !== 0) {
                return $cmp;
            }
            $ta = $a['published_at'] ?? '9999';
            $tb = $b['published_at'] ?? '9999';
            $time = strcmp((string) $ta, (string) $tb);
            return $time !== 0 ? $time : ($a['story']['id'] <=> $b['story']['id']);
        });

        $used = 0;
        $rank = 1;
        $includedCount = 0;
        $sourcesUsed = [];
        foreach ($scored as $row) {
            $seconds = (int) $row['target_seconds'];
            $include = $row['auto_include'] && ($used + $seconds) <= $budgetSeconds;
            if ($include) {
                $used += $seconds;
                $includedCount++;
                foreach ($row['source_ids'] as $sourceId) {
                    $sourcesUsed[$sourceId] = true;
                }
            }
            $this->db->pdo()->prepare(
                'INSERT INTO selections (run_id, story_id, included, score, score_breakdown_json, `rank`, reason_json, classification, target_seconds, manual_override, version)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 1)'
            )->execute([
                $runId,
                $row['story']['id'],
                $include ? 1 : 0,
                $row['score'],
                json_encode($row['breakdown'], JSON_UNESCAPED_SLASHES),
                $rank++,
                json_encode(['reasons' => $row['reasons'], 'ranking_version' => self::RANKING_VERSION, 'topics' => $row['topics']], JSON_UNESCAPED_SLASHES),
                $row['classification'],
                $seconds,
            ]);
        }

        $sourceGap = $includedCount > 0 && count($sourcesUsed) <= 1;
        if ($live) {
            $note = count($clusters) === 0
                ? 'No eligible live articles fell inside the lookback window. Check the feed results and rejected articles.'
                : sprintf('Selected %d of %d live stories for review in the editorial studio.%s', $includedCount, count($clusters), $sourceGap ? ' Included stories currently share one source.' : '');
            if ($includedCount === 0 && $clusters !== []) {
                $note .= ' Enable a topic, or map your feeds to an enabled topic, to auto-select stories.';
            }
            return ['state' => 'succeeded', 'progress' => [
                'clusters' => count($clusters),
                'included' => $includedCount,
                'budget_seconds' => $budgetSeconds,
                'used_seconds' => $used,
                'ranking_version' => self::RANKING_VERSION,
                'source_gap' => $sourceGap,
                'feed_mode' => FeedMode::LIVE_FEEDS,
                'note' => mb_substr($note, 0, 255),
            ]];
        }
        return ['state' => 'succeeded', 'progress' => [
            'clusters' => count($clusters),
            'included' => $includedCount,
            'budget_seconds' => $budgetSeconds,
            'used_seconds' => $used,
            'ranking_version' => self::RANKING_VERSION,
            'source_gap' => $sourceGap,
            'note' => $sourceGap
                ? 'Selection is inspectable in the editorial studio. Included stories currently share one source. Later fixture stages can follow. Fixture material is never published.'
                : 'Selection is inspectable in the editorial studio. Later fixture stages can follow. Fixture material is never published.',
        ]];
    }

    /** @return list<array<string, mixed>> */
    public function cardsForRun(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT sel.*, st.public_id AS story_public_id, st.canonical_title, st.summary, st.lifecycle_status, st.last_reported_at
             FROM selections sel
             JOIN stories st ON st.id = sel.story_id
             WHERE sel.run_id = ?
             ORDER BY sel.`rank` ASC, sel.id ASC'
        );
        $stmt->execute([$runId]);
        $cards = $stmt->fetchAll();
        foreach ($cards as &$card) {
            $articles = $this->db->pdo()->prepare(
                'SELECT a.title, a.canonical_url, a.original_url, a.publisher, a.published_at, a.allowed_excerpt
                 FROM story_articles sa JOIN articles a ON a.id = sa.article_id
                 WHERE sa.story_id = ? ORDER BY a.published_at ASC, a.id ASC'
            );
            $articles->execute([$card['story_id']]);
            $card['articles'] = $articles->fetchAll();
            $card['breakdown'] = json_decode((string) $card['score_breakdown_json'], true) ?: [];
            $card['reasons'] = json_decode((string) ($card['reason_json'] ?? '{}'), true) ?: [];
        }
        unset($card);
        return $cards;
    }

    /** @return array{ok:bool,error:?string} */
    public function applyEdit(int $runId, int $selectionId, string $action): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM selections WHERE id = ? AND run_id = ?');
        $stmt->execute([$selectionId, $runId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return ['ok' => false, 'error' => 'That selection is not part of this run.'];
        }
        $draft = $this->db->pdo()->prepare('SELECT id FROM live_drafts WHERE run_id = ?');
        $draft->execute([$runId]);
        if ($draft->fetchColumn() !== false) {
            return ['ok' => false, 'error' => 'Stories are fixed once a live draft has been confirmed.'];
        }
        if ($action === 'include') {
            $story = $this->storyText((int) $row['story_id']);
            $blocked = $this->exclusions->evaluate($story, $this->settings->exclusions());
            if ($blocked['blocked']) {
                return ['ok' => false, 'error' => 'Hard policy still excludes this story. Change the exclusion rule explicitly to include it.'];
            }
            $this->db->pdo()->prepare('UPDATE selections SET included = 1, manual_override = 1, version = version + 1 WHERE id = ?')->execute([$selectionId]);
        } elseif ($action === 'exclude') {
            $this->db->pdo()->prepare('UPDATE selections SET included = 0, manual_override = 1, version = version + 1 WHERE id = ?')->execute([$selectionId]);
        } elseif ($action === 'up' || $action === 'down') {
            $this->move($runId, $row, $action);
        } else {
            return ['ok' => false, 'error' => 'Unknown editorial action.'];
        }
        return ['ok' => true, 'error' => null];
    }

    public function estimatedIncludedSeconds(int $runId): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COALESCE(SUM(target_seconds), 0) FROM selections WHERE run_id = ? AND included = 1');
        $stmt->execute([$runId]);
        return (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $cluster @param list<array<string, mixed>> $topicRows @return array<string, mixed> */
    private function persistStory(array $cluster, int $runId, array $topicRows): array
    {
        $fingerprint = (string) $cluster['fingerprint'];
        $match = $this->db->pdo()->prepare('SELECT * FROM stories WHERE fingerprint = ? AND merged_into_id IS NULL ORDER BY id DESC LIMIT 1');
        $match->execute([$fingerprint]);
        $story = $match->fetch();
        $now = $this->db->now();
        $classification = 'new';
        if ($story === false) {
            $public = Uuid::v4();
            $this->db->pdo()->prepare(
                'INSERT INTO stories (public_id, canonical_title, summary, lifecycle_status, first_seen_at, last_seen_at, last_reported_at, fingerprint, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?)'
            )->execute([
                $public,
                mb_substr($cluster['title'], 0, 255),
                $cluster['articles'][0]['allowed_excerpt'] ?? null,
                'emerging',
                $now,
                $now,
                $fingerprint,
                $now,
            ]);
            $id = (int) $this->db->pdo()->lastInsertId();
            $story = ['id' => $id, 'public_id' => $public, 'canonical_title' => $cluster['title'], 'last_reported_at' => null, 'fingerprint' => $fingerprint];
        } else {
            $this->db->pdo()->prepare('UPDATE stories SET last_seen_at = ?, updated_at = ?, lifecycle_status = ? WHERE id = ?')
                ->execute([$now, $now, $story['last_reported_at'] ? 'active' : 'emerging', $story['id']]);
            $classification = $story['last_reported_at'] ? 'update' : 'new';
            if ($story['last_reported_at'] && ($story['fingerprint'] === $fingerprint)) {
                $classification = 'unchanged';
            }
        }
        foreach ($cluster['articles'] as $article) {
            $this->db->pdo()->prepare(
                'INSERT IGNORE INTO story_articles (story_id, article_id, relevance_score, evidence_role, linked_at, origin)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$story['id'], $article['id'], 1, 'report', $now, 'cluster']);
        }
        foreach ($this->topicMatches($cluster, $topicRows) as $topicMatch) {
            $this->db->pdo()->prepare('INSERT IGNORE INTO story_topics (story_id, topic_id, relevance) VALUES (?, ?, ?)')
                ->execute([$story['id'], $topicMatch['topic_id'], $topicMatch['score']]);
        }
        $prev = $this->db->pdo()->prepare('SELECT id FROM story_updates WHERE story_id = ? ORDER BY id DESC LIMIT 1');
        $prev->execute([$story['id']]);
        $previousId = $prev->fetchColumn();
        $this->db->pdo()->prepare(
            'INSERT INTO story_updates (story_id, run_id, classification, delta_summary, evidence_json, created_at, previous_update_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $story['id'],
            $runId,
            $classification,
            $classification === 'new' ? 'First seen from ingested sources. Not yet reported.' : 'Seen again from ingested sources. Coverage advances only after publication.',
            json_encode(['article_ids' => array_map(static fn (array $a): int => (int) $a['id'], $cluster['articles'])], JSON_UNESCAPED_SLASHES),
            $now,
            $previousId === false ? null : $previousId,
        ]);
        $story['classification'] = $classification;
        return $story;
    }

    /**
     * @param array<string, mixed> $cluster
     * @param array<string, mixed> $story
     * @param list<array<string, mixed>> $topicRows
     * @return array<string, mixed>
     */
    private function scoreCluster(array $cluster, array $story, array $topicRows, \DateTimeImmutable $cutoff): array
    {
        $matches = $this->topicMatches($cluster, $topicRows);
        $sourceIds = [];
        $hosts = [];
        $published = [];
        $excerpt = false;
        foreach ($cluster['articles'] as $article) {
            if (!empty($article['source_id'])) {
                $sourceIds[(int) $article['source_id']] = true;
            }
            if (!empty($article['host'])) {
                $hosts[(string) $article['host']] = true;
            }
            if (!empty($article['published_at'])) {
                $published[] = (string) $article['published_at'];
            }
            if (!empty($article['allowed_excerpt'])) {
                $excerpt = true;
            }
        }
        sort($published);
        $independent = max(count($hosts), count($sourceIds), 1);
        $significance = 10 + (count($cluster['articles']) > 1 ? 8 : 0) + ($independent > 1 ? 7 : 0);
        $novelty = match ($story['classification'] ?? 'new') {
            'unchanged' => 4,
            'update' => 12,
            default => 20,
        };
        $evidence = min(15, ($independent * 5) + ($excerpt ? 2 : 0));
        $geo = 0;
        foreach ($matches as $match) {
            if (str_contains(mb_strtolower($match['name']), 'local')) {
                $geo = 10;
            }
        }
        $parts = [
            'topic' => $this->topics->topicPoints($matches),
            'significance' => min(25, $significance),
            'novelty' => $novelty,
            'evidence' => $evidence,
            'geo' => $geo,
            'feedback' => 0,
        ];
        $scored = $this->ranking->score($parts);
        $reasons = [];
        if ($matches === []) {
            $reasons[] = 'No enabled topic matched this cluster.';
        } else {
            $reasons[] = 'Matched topic: ' . $matches[0]['name'] . (!empty($matches[0]['mapped']) ? ' (mapped from the feed).' : '.');
        }
        if ($independent > 1) {
            $reasons[] = 'Independent corroborating sources are present.';
        } else {
            $reasons[] = 'Only one source is attached so far.';
        }
        if (($story['classification'] ?? '') === 'unchanged') {
            $reasons[] = 'Story memory shows no material change since the last report.';
        }
        $auto = $matches !== [] && ($story['classification'] ?? 'new') !== 'unchanged';
        if (!$auto && $matches === []) {
            $reasons[] = 'Not auto-selected because no enabled topic matched.';
        }
        $seconds = 90;
        return [
            'score' => $scored['score'],
            'breakdown' => $scored['breakdown'],
            'reasons' => $reasons,
            'topics' => array_map(static fn (array $m): string => $m['name'], $matches),
            'classification' => $story['classification'] ?? 'new',
            'target_seconds' => $seconds,
            'auto_include' => $auto,
            'source_ids' => array_keys($sourceIds),
            'published_at' => $published[0] ?? $cutoff->format('Y-m-d H:i:s.u'),
        ];
    }

    /**
     * @param array<string, mixed> $cluster
     * @param list<array<string, mixed>> $topicRows
     * @return list<array<string, mixed>>
     */
    private function topicMatches(array $cluster, array $topicRows): array
    {
        $text = $cluster['title'] . ' ' . implode(' ', array_map(static fn (array $a): string => (string) ($a['allowed_excerpt'] ?? ''), $cluster['articles']));
        $matches = $this->topics->match($text, $topicRows);
        $mapped = $cluster['mapped_topic_ids'] ?? [];
        if ($mapped === []) {
            return $matches;
        }
        $seen = array_fill_keys(array_column($matches, 'topic_id'), true);
        foreach ($topicRows as $topic) {
            $id = (int) $topic['id'];
            if (isset($seen[$id]) || !in_array($id, $mapped, true) || (isset($topic['enabled']) && !(int) $topic['enabled'])) {
                continue;
            }
            $matches[] = [
                'topic_id' => $id,
                'score' => 0.5,
                'priority' => (string) ($topic['priority'] ?? 'optional'),
                'name' => (string) ($topic['name'] ?? ''),
                'mapped' => true,
            ];
        }
        return $matches;
    }

    /** @param array<string, mixed> $format */
    private function timeBudgetSeconds(array $format): int
    {
        $minutes = (int) ($format['target_minutes'] ?? 15);
        $wpm = (int) ($format['words_per_minute'] ?? 150);
        $spoken = (int) round(($minutes * $wpm / 150) * 60);
        return max(180, $spoken - 90);
    }

    /** @return list<array<string, mixed>> */
    private function candidateArticles(\DateTimeImmutable $start, \DateTimeImmutable $cutoff, string $feedMode): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.*, s.host, s.quality_tier, s.priority AS source_priority, s.enabled AS source_enabled
             FROM articles a
             LEFT JOIN sources s ON s.id = a.source_id
             WHERE a.published_at IS NULL OR (a.published_at >= ? AND a.published_at <= ?)
             ORDER BY a.published_at ASC, a.id ASC'
        );
        $stmt->execute([$start->format('Y-m-d H:i:s.u'), $cutoff->format('Y-m-d H:i:s.u')]);
        $wantFixture = $feedMode === FeedMode::FIXTURE;
        return array_values(array_filter($stmt->fetchAll(), static function (array $article) use ($wantFixture, $feedMode): bool {
            $meta = json_decode((string) ($article['metadata_json'] ?? '{}'), true) ?: [];
            $isFixture = !empty($meta['fixture']) || FeedMode::isFixtureHost((string) ($article['host'] ?? $article['canonical_url']));
            if ($isFixture !== $wantFixture) {
                return false;
            }
            return $feedMode !== FeedMode::LIVE_FEEDS || (int) ($article['source_enabled'] ?? 0) === 1;
        }));
    }

    /** @param array<string, mixed> $row */
    private function move(int $runId, array $row, string $direction): void
    {
        $sql = $direction === 'up'
            ? 'SELECT * FROM selections WHERE run_id = ? AND `rank` < ? ORDER BY `rank` DESC LIMIT 1'
            : 'SELECT * FROM selections WHERE run_id = ? AND `rank` > ? ORDER BY `rank` ASC LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$runId, $row['rank']]);
        $other = $stmt->fetch();
        if ($other === false) {
            return;
        }
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE selections SET `rank` = ?, manual_override = 1, version = version + 1 WHERE id = ?')->execute([$other['rank'], $row['id']]);
        $pdo->prepare('UPDATE selections SET `rank` = ?, manual_override = 1, version = version + 1 WHERE id = ?')->execute([$row['rank'], $other['id']]);
    }

    private function storyText(int $storyId): string
    {
        $story = $this->db->pdo()->prepare('SELECT canonical_title, summary FROM stories WHERE id = ?');
        $story->execute([$storyId]);
        $row = $story->fetch() ?: ['canonical_title' => '', 'summary' => ''];
        return ($row['canonical_title'] ?? '') . ' ' . ($row['summary'] ?? '');
    }

    /** @return array<string, mixed> */
    private function editionForRun(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT e.*, r.feed_mode FROM editions e JOIN runs r ON r.edition_id = e.id WHERE r.id = ?');
        $stmt->execute([$runId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new \RuntimeException('Edition missing for selection.');
        }
        return $row;
    }

    private function lastSuccessfulCutoff(): ?\DateTimeImmutable
    {
        $value = $this->db->pdo()->query(
            "SELECT e.cutoff_at FROM editions e
             JOIN episodes p ON p.edition_id = e.id
             WHERE p.status = 'published' AND e.edition_type = 'standard'
             ORDER BY p.published_at DESC LIMIT 1"
        )->fetchColumn();
        if ($value === false || $value === null) {
            return null;
        }
        return new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }
}
