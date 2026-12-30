<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Editorial\ArticleWindow;
use MorningBrief\Domain\Editorial\CandidateSampler;
use MorningBrief\Domain\Editorial\Clustering;
use MorningBrief\Domain\Editorial\Exclusions;
use MorningBrief\Domain\Editorial\Ranking;
use MorningBrief\Domain\Editorial\StoryMemory;
use MorningBrief\Domain\Editorial\TopicMatcher;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Uuid;

final class SelectionService
{
    public const RANKING_VERSION = 'ranking-v1';

    private ?DealFilterService $deals = null;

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

    public function setDealFilter(DealFilterService $deals): void
    {
        $this->deals = $deals;
    }

    /**
     * Live articles selection would consider, before the deal filter.
     *
     * @return list<array<string, mixed>>
     */
    public function liveEligible(int $runId): array
    {
        [$window, $feedMode] = $this->windowFor($runId);
        if ($feedMode !== FeedMode::LIVE_FEEDS) {
            return [];
        }
        $articles = $this->candidateArticles($window['start'], $window['cutoff'], $feedMode);
        $articles = array_values(array_filter($articles, static fn (array $a): bool => $a['published_at'] !== null));
        $articles = CandidateSampler::sample($articles, $window['start'], $window['cutoff']);
        $rules = $this->settings->exclusions();
        $eligible = [];
        foreach ($articles as $article) {
            $meta = json_decode((string) ($article['metadata_json'] ?? '{}'), true) ?: [];
            if (!empty($meta['date_unverified'])) {
                continue;
            }
            if ($this->exclusions->evaluate($article['title'] . ' ' . ($article['allowed_excerpt'] ?? ''), $rules)['blocked']) {
                continue;
            }
            $eligible[] = $article;
        }
        return $eligible;
    }

    /** @return array{0: array{start:\DateTimeImmutable,cutoff:\DateTimeImmutable}, 1: string, 2: \DateTimeImmutable} */
    private function windowFor(int $runId): array
    {
        $edition = $this->editionForRun($runId);
        $lookback = $this->settings->get('lookback') ?? [];
        $cutoff = new \DateTimeImmutable((string) $edition['cutoff_at'], new \DateTimeZone('UTC'));
        $auto = ScheduleService::automaticFor($this->db, $runId);
        $window = $auto !== null
            ? $this->window->resolve($cutoff, null, (int) $auto['hours_back'], (int) $auto['hours_back'])
            : $this->window->resolve(
                $cutoff,
                $this->lastSuccessfulCutoff(),
                (int) ($lookback['first_run_hours'] ?? 24),
                (int) ($lookback['catch_up_cap_hours'] ?? 72),
            );
        return [$window, (string) $edition['feed_mode'], $cutoff];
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

        [$window, $feedMode, $cutoff] = $this->windowFor($runId);
        $auto = ScheduleService::automaticFor($this->db, $runId);
        $live = $feedMode === FeedMode::LIVE_FEEDS;
        $articles = $this->candidateArticles($window['start'], $window['cutoff'], $feedMode);
        $available = count($articles);
        if ($live) {
            $articles = array_values(array_filter($articles, static fn (array $a): bool => $a['published_at'] !== null));
            $available = count($articles);
            $articles = CandidateSampler::sample($articles, $window['start'], $window['cutoff']);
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
        $filtered = [];
        if ($live && $this->deals !== null) {
            $promos = $this->deals->promoMap($runId);
            $kept = [];
            foreach ($eligible as $article) {
                if (isset($promos[(int) $article['id']])) {
                    $filtered[] = $article + ['filter_reason' => $promos[(int) $article['id']]];
                    continue;
                }
                $kept[] = $article;
            }
            $eligible = $kept;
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
        if ($auto !== null && $auto['episode_minutes'] !== null) {
            $format['target_minutes'] = (int) $auto['episode_minutes'];
        }
        $budgetSeconds = $this->timeBudgetSeconds($format);
        if ($live) {
            $clusters = $this->remember($clusters, $runId, $cutoff, $topicRows);
        }
        $scored = [];
        $memoryCounts = ['unchanged' => 0, 'update' => 0];
        $seenStories = [];
        foreach ($clusters as $cluster) {
            $story = $this->persistStory($cluster, $runId, $topicRows, $live);
            if ($live && isset($seenStories[$story['id']])) {
                continue;
            }
            $seenStories[$story['id']] = true;
            if (isset($memoryCounts[$story['classification']])) {
                $memoryCounts[$story['classification']]++;
            }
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
                json_encode(['reasons' => $row['reasons'], 'ranking_version' => self::RANKING_VERSION, 'topics' => $row['topics']] + (isset($row['story']['memory']) ? ['memory' => $row['story']['memory']] : []), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                $row['classification'],
                $seconds,
            ]);
        }

        foreach ($filtered as $article) {
            $cluster = [
                'title' => (string) $article['title'],
                'fingerprint' => hash('sha256', FeedMode::LIVE_FEEDS . ':promo:' . $article['id']),
                'articles' => [$article],
                'mapped_topic_ids' => $sourceTopics[(int) ($article['source_id'] ?? 0)] ?? [],
            ];
            $story = $this->persistStory($cluster, $runId, $topicRows, true);
            $score = $this->scoreCluster($cluster, $story, $topicRows, $window['cutoff']);
            $reason = 'Filtered as a deal or advert: ' . (string) $article['filter_reason'];
            $this->db->pdo()->prepare(
                'INSERT INTO selections (run_id, story_id, included, score, score_breakdown_json, `rank`, reason_json, classification, target_seconds, manual_override, version)
                 VALUES (?, ?, 0, ?, ?, ?, ?, ?, ?, 0, 1)'
            )->execute([
                $runId,
                $story['id'],
                $score['score'],
                json_encode($score['breakdown'], JSON_UNESCAPED_SLASHES),
                $rank++,
                json_encode(['reasons' => [$reason], 'ranking_version' => self::RANKING_VERSION, 'topics' => $score['topics'], 'deal_filter' => true], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                'promo',
                $score['target_seconds'],
            ]);
        }

        $sourceGap = $includedCount > 0 && count($sourcesUsed) <= 1;
        if ($live) {
            $note = count($clusters) === 0
                ? 'No eligible live articles fell inside the lookback window. Check the feed results and rejected articles.'
                : sprintf('Selected %d of %d live stories for review in the editorial studio.%s', $includedCount, count($clusters), $sourceGap ? ' Included stories currently share one source.' : '');
            if ($memoryCounts['unchanged'] > 0) {
                $note .= ' ' . $memoryCounts['unchanged'] . ' already covered without change.';
            }
            if ($includedCount === 0 && count($clusters) > $memoryCounts['unchanged']) {
                $note .= ' Enable a topic, or map your feeds to an enabled topic, to auto-select stories.';
            }
            if ($filtered !== []) {
                $note .= ' ' . count($filtered) . ' item' . (count($filtered) === 1 ? ' was' : 's were') . ' filtered as deals or adverts.';
            }
            return ['state' => 'succeeded', 'progress' => [
                'clusters' => count($clusters),
                'included' => $includedCount,
                'budget_seconds' => $budgetSeconds,
                'used_seconds' => $used,
                'ranking_version' => self::RANKING_VERSION,
                'source_gap' => $sourceGap,
                'candidates' => count($articles),
                'available' => $available,
                'unchanged' => $memoryCounts['unchanged'],
                'updates' => $memoryCounts['update'],
                'filtered' => count($filtered),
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

    /** Attaches story memory to live clusters and merges clusters that continue the same story. */
    private function remember(array $clusters, int $runId, \DateTimeImmutable $cutoff, array $topicRows): array
    {
        $memory = $this->memory($runId, $cutoff);
        if ($memory === []) {
            return $clusters;
        }
        $out = [];
        $byStory = [];
        foreach ($clusters as $cluster) {
            $articles = $cluster['articles'];
            $text = implode(' ', array_map(static fn (array $a): string => $a['title'] . '. ' . ($a['allowed_excerpt'] ?? ''), $articles));
            $at = max(array_map(static fn (array $a): int => (int) strtotime($a['published_at'] . ' UTC'), $articles));
            $hit = StoryMemory::match([
                'title' => (string) $cluster['title'], 'text' => $text, 'at' => $at,
                'article_ids' => array_map(static fn (array $a): int => (int) $a['id'], $articles),
                'topics' => array_map('intval', array_column($this->topicMatches($cluster, $topicRows), 'topic_id')),
            ], $memory);
            if ($hit === null) {
                $out[] = $cluster;
                continue;
            }
            $sid = $hit['story_id'];
            if (isset($byStory[$sid])) {
                $i = $byStory[$sid];
                $out[$i]['articles'] = [...$out[$i]['articles'], ...$articles];
                $out[$i]['mapped_topic_ids'] = array_values(array_unique([...$out[$i]['mapped_topic_ids'], ...$cluster['mapped_topic_ids']]));
                continue;
            }
            $cluster['hit'] = $hit;
            $byStory[$sid] = count($out);
            $out[] = $cluster;
        }
        foreach ($out as &$cluster) {
            if (!isset($cluster['hit'])) {
                continue;
            }
            $hit = $cluster['hit'];
            unset($cluster['hit']);
            $change = StoryMemory::change($cluster['articles'], $hit);
            $cluster['memory'] = [
                'story_id' => $hit['story_id'], 'classification' => $change['classification'], 'delta' => mb_substr($change['delta'], 0, 240),
                'title' => $hit['title'], 'summary' => $hit['summary'], 'claims' => $hit['claims'], 'when' => $hit['when'],
                'similarity' => $hit['similarity'], 'fresh' => $change['fresh'], 'source' => $hit['source'],
            ];
        }
        unset($cluster);
        return $out;
    }

    /** Stories published recently, plus stories held for review by another scheduled run. */
    private function memory(int $runId, \DateTimeImmutable $cutoff): array
    {
        $pdo = $this->db->pdo();
        $since = $cutoff->modify('-' . StoryMemory::DAYS . ' days')->format('Y-m-d H:i:s.u');
        $stmt = $pdo->prepare(
            "SELECT es.story_id, es.title_snapshot, es.summary_snapshot, es.claim_snapshot_json, ed.cutoff_at, ed.local_date, f.run_id
             FROM episode_stories es JOIN episodes e ON e.id = es.episode_id JOIN editions ed ON ed.id = e.edition_id
             JOIN live_finishes f ON f.episode_id = e.id
             WHERE e.status = 'published' AND ed.cutoff_at >= ? AND f.run_id <> ? ORDER BY ed.cutoff_at DESC, e.id DESC LIMIT 300"
        );
        $stmt->execute([$since, $runId]);
        $rows = array_map(static fn (array $r): array => $r + ['source' => 'published'], $stmt->fetchAll());
        $held = $pdo->prepare(
            "SELECT sel.story_id, st.canonical_title AS title_snapshot, st.summary AS summary_snapshot, NULL AS claim_snapshot_json, a.cutoff_at, a.local_date, a.run_id
             FROM automatic_runs a JOIN selections sel ON sel.run_id = a.run_id AND sel.included = 1 JOIN stories st ON st.id = sel.story_id
             JOIN live_finishes f ON f.run_id = a.run_id AND f.state = 'ready'
             WHERE a.state = 'held' AND a.cutoff_at >= ? AND a.run_id <> ? ORDER BY a.cutoff_at DESC LIMIT 100"
        );
        $held->execute([$since, $runId]);
        foreach ($held->fetchAll() as $r) {
            $rows[] = $r + ['source' => 'held'];
        }
        $packet = $pdo->prepare('SELECT packet_json FROM research_packets WHERE run_id = ? AND story_id = ? ORDER BY id DESC LIMIT 1');
        $article = $pdo->prepare('SELECT id, title, allowed_excerpt, published_at FROM articles WHERE id = ?');
        $topics = $pdo->prepare('SELECT topic_id FROM story_topics WHERE story_id = ?');
        $memory = [];
        foreach ($rows as $r) {
            $sid = (int) $r['story_id'];
            $packet->execute([$r['run_id'], $sid]);
            $p = json_decode((string) $packet->fetchColumn(), true);
            if (!is_array($p)) {
                continue;
            }
            $ids = array_map('intval', array_column($p['sources'] ?? [], 'article_id'));
            $seen = $pdo->prepare("SELECT evidence_json FROM story_updates WHERE run_id = ? AND story_id = ? AND classification <> 'reported' ORDER BY id LIMIT 1");
            $seen->execute([$r['run_id'], $sid]);
            $ids = array_values(array_unique([...$ids, ...array_map('intval', (json_decode((string) $seen->fetchColumn(), true)['article_ids'] ?? []))]));
            $text = '';
            $until = 0;
            foreach ($ids as $id) {
                $article->execute([$id]);
                $a = $article->fetch();
                if ($a !== false) {
                    $text .= ' ' . $a['title'] . '. ' . $a['allowed_excerpt'];
                    $until = max($until, (int) strtotime($a['published_at'] . ' UTC'));
                }
            }
            $claims = array_map(static fn (array $c): string => (string) $c['assertion'], array_values(array_filter($p['claims'] ?? [], static fn (array $c): bool => empty($c['recap']))));
            if (isset($memory[$sid])) {
                $memory[$sid]['article_ids'] = array_values(array_unique([...$memory[$sid]['article_ids'], ...$ids]));
                $memory[$sid]['text'] .= ' ' . $text . ' ' . implode(' ', $claims);
                continue;
            }
            $topics->execute([$sid]);
            $at = (int) strtotime($r['cutoff_at'] . ' UTC');
            $memory[$sid] = [
                'story_id' => $sid, 'title' => (string) $p['headline'], 'summary' => (string) $p['synopsis'], 'claims' => array_slice($claims, 0, 3),
                'text' => $p['synopsis'] . ' ' . implode(' ', $claims) . ' ' . $text, 'article_ids' => $ids, 'at' => $at,
                'covered_until' => $until > 0 ? $until : $at, 'topics' => array_map('intval', $topics->fetchAll(\PDO::FETCH_COLUMN)),
                'when' => (new \DateTimeImmutable($r['local_date'] . ' 12:00:00'))->format('D j M'), 'source' => $r['source'],
            ];
        }
        foreach ($memory as &$m) {
            $m['profile'] = StoryMemory::profile($m['title'], $m['text']);
        }
        unset($m);
        return array_values($memory);
    }

    /** @param array<string, mixed> $cluster @param list<array<string, mixed>> $topicRows @return array<string, mixed> */
    private function persistStory(array $cluster, int $runId, array $topicRows, bool $live = false): array
    {
        $fingerprint = (string) $cluster['fingerprint'];
        $memory = $cluster['memory'] ?? null;
        if ($memory !== null) {
            $match = $this->db->pdo()->prepare('SELECT * FROM stories WHERE id = ?');
            $match->execute([$memory['story_id']]);
        } else {
            $match = $this->db->pdo()->prepare('SELECT * FROM stories WHERE fingerprint = ? AND merged_into_id IS NULL ORDER BY id DESC LIMIT 1');
            $match->execute([$fingerprint]);
        }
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
            if ($live && $memory === null) {
                // An older or withdrawn report of the same headline is treated as a new occurrence.
                $classification = 'new';
            }
        }
        if ($memory !== null) {
            $classification = $memory['classification'];
        }
        if ($live) {
            $text = $cluster['title'] . '. ' . implode(' ', array_map(static fn (array $a): string => (string) ($a['allowed_excerpt'] ?? ''), $cluster['articles']));
            $this->db->pdo()->prepare('UPDATE stories SET entities_json = ?, event_date = COALESCE(event_date, ?) WHERE id = ?')
                ->execute([json_encode(StoryMemory::entityList(mb_substr($text, 0, 2000))), substr((string) $cluster['articles'][0]['published_at'], 0, 10), $story['id']]);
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
            $memory['delta'] ?? ($classification === 'new' ? 'First seen from ingested sources. Not yet reported.' : 'Seen again from ingested sources. Coverage advances only after publication.'),
            json_encode(['article_ids' => array_map(static fn (array $a): int => (int) $a['id'], $cluster['articles'])], JSON_UNESCAPED_SLASHES),
            $now,
            $previousId === false ? null : $previousId,
        ]);
        $story['classification'] = $classification;
        if ($memory !== null) {
            $story['memory'] = $memory;
        }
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
        if (isset($story['memory'])) {
            $m = $story['memory'];
            array_unshift($reasons, ($m['classification'] === 'update' ? 'Update to "' . $m['title'] . '", covered ' . $m['when'] . '. ' . $m['delta'] . '.' : 'Already covered ' . $m['when'] . ' as "' . $m['title'] . '" with no meaningful change.'));
        } elseif (($story['classification'] ?? '') === 'unchanged') {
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
