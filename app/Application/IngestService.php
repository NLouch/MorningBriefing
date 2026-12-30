<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Editorial\ArticleWindow;
use MorningBrief\Domain\Editorial\CanonicalUrl;
use MorningBrief\Domain\Editorial\Exclusions;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Adapters\AdapterResult;
use MorningBrief\Infrastructure\Adapters\RssFeedAdapter;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;

final class IngestService
{
    /** Seconds all feeds of one run may take together, leaving room inside the dashboard's 20-second pass. */
    public const LIVE_BUDGET_SECONDS = 12.0;
    public const LIVE_FEED_TIMEOUT = 5.0;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly AdapterFactory $adapters,
        private readonly Clock $clock,
        private readonly ArticleWindow $window = new ArticleWindow(),
        private readonly CanonicalUrl $canonical = new CanonicalUrl(),
        private readonly Exclusions $exclusions = new Exclusions(),
        private readonly float $liveBudgetSeconds = self::LIVE_BUDGET_SECONDS,
    ) {
    }

    /**
     * @param array<string, mixed> $unit
     * @return array{state:string,progress:array<string,mixed>}
     */
    public function ingest(array $unit): array
    {
        if (FeedMode::isLiveFeeds($unit)) {
            return $this->ingestLive($unit);
        }
        $sources = array_values(array_filter($this->settings->sources(), static fn (array $s): bool => (int) $s['enabled'] === 1));
        if ($this->adapters->useFixtures()) {
            // Real feeds belong to live-feed runs and are left alone by fixture runs.
            $sources = array_values(array_filter($sources, static fn (array $s): bool => FeedMode::isFixtureHost((string) $s['normalized_url'])));
        }
        if ($sources === []) {
            return ['state' => 'succeeded', 'progress' => ['sources' => 0, 'note' => 'No enabled feeds. Paid or scraped sources stay off until added.']];
        }

        $edition = $this->editionForRun((int) $unit['run_id']);
        $lookback = $this->settings->get('lookback') ?? [];
        $window = $this->window->resolve(
            new \DateTimeImmutable((string) $edition['cutoff_at'], new \DateTimeZone('UTC')),
            $this->lastSuccessfulCutoff(),
            (int) ($lookback['first_run_hours'] ?? 24),
            (int) ($lookback['catch_up_cap_hours'] ?? 72),
        );
        $rules = $this->settings->exclusions();
        $adapter = $this->adapters->feed();
        $saved = 0;
        $rejected = 0;
        $failed = 0;
        $fixture = $this->adapters->useFixtures();
        $budgetEnd = microtime(true) + $this->liveBudgetSeconds;

        foreach ($sources as $source) {
            $started = hrtime(true);
            $request = [
                'url' => $source['normalized_url'],
                'etag' => $source['etag'],
                'last_modified' => $source['last_modified'],
                'fixture_anchor' => $window['cutoff']->format('Y-m-d H:i:s'),
            ];
            $key = hash('sha256', 'feed:' . $source['id'] . ':' . $unit['run_id']);
            if ($fixture) {
                $result = $adapter->execute($request, $key);
            } else {
                $remaining = $budgetEnd - microtime(true);
                $result = $remaining < 0.5
                    ? AdapterResult::blocked('feed_budget', 'Not fetched: this run used up its feed time budget.')
                    : $this->fetchLive($request['url'], $request, $key, min(self::LIVE_FEED_TIMEOUT, $remaining));
            }
            $elapsed = (int) ((hrtime(true) - $started) / 1_000_000);
            $status = (int) ($result->data['status'] ?? ($result->ok ? 200 : 0));
            $this->recordIngest((int) $unit['run_id'], (int) $source['id'], (string) $source['normalized_url'], $status, $elapsed, $result->errorCode, [
                'items' => count($result->data['items'] ?? []),
                'fixture' => $fixture,
            ]);
            $this->markSource((int) $source['id'], $result->ok, $result->data);

            if (!$result->ok) {
                $failed++;
                continue;
            }
            if (!empty($result->data['not_modified'])) {
                continue;
            }
            foreach ($result->data['items'] as $item) {
                $outcome = $this->storeItem((int) $unit['run_id'], $source, $item, $rules, $window, $fixture);
                if ($outcome === 'saved') {
                    $saved++;
                } elseif ($outcome === 'rejected') {
                    $rejected++;
                }
            }
        }

        $note = $fixture
            ? 'Fixture ingest used labelled synthetic feeds. These items are not a published edition.'
            : 'Enabled feeds were fetched. A broken feed did not block the others.';
        return ['state' => 'succeeded', 'progress' => [
            'articles' => $saved,
            'rejected' => $rejected,
            'failed_sources' => $failed,
            'sources' => count($sources),
            'window_start' => $window['start']->format('Y-m-d H:i:s.u'),
            'cutoff_at' => $window['cutoff']->format('Y-m-d H:i:s.u'),
            'fixture' => $fixture,
            'note' => $note,
        ]];
    }

    /**
     * Fetches the enabled real feeds for a live-feed run within one shared time budget.
     *
     * @param array<string, mixed> $unit
     * @return array{state:string,progress:array<string,mixed>,error?:string}
     */
    private function ingestLive(array $unit): array
    {
        $runId = (int) $unit['run_id'];
        $sources = [];
        $fixtureSkipped = 0;
        foreach ($this->settings->sources() as $source) {
            if ((int) $source['enabled'] !== 1) {
                continue;
            }
            if (FeedMode::isFixtureHost((string) $source['normalized_url'])) {
                $fixtureSkipped++;
                continue;
            }
            $sources[] = $source;
        }
        if ($sources === []) {
            return ['state' => 'blocked', 'error' => 'no_live_feeds', 'progress' => [
                'sources' => 0,
                'fixture_sources_skipped' => $fixtureSkipped,
                'feed_mode' => FeedMode::LIVE_FEEDS,
                'note' => 'No real feeds are enabled. Add and enable an RSS or Atom feed on the Sources page.',
            ]];
        }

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
        $rules = $this->settings->exclusions();
        $totals = ['saved' => 0, 'rejected' => 0, 'duplicate' => 0];
        $failed = 0;
        $budgetEnd = microtime(true) + $this->liveBudgetSeconds;

        foreach ($sources as $source) {
            $started = hrtime(true);
            $remaining = $budgetEnd - microtime(true);
            $url = (string) $source['normalized_url'];
            $result = $remaining < 0.5
                ? AdapterResult::blocked('feed_budget', 'Not fetched: this run used up its feed time budget.')
                : $this->fetchLive($url, ['url' => $url], hash('sha256', 'feed:' . $source['id'] . ':' . $runId), min(self::LIVE_FEED_TIMEOUT, $remaining));
            $elapsed = (int) ((hrtime(true) - $started) / 1_000_000);
            $counts = ['saved' => 0, 'rejected' => 0, 'duplicate' => 0];
            $newest = null;
            if ($result->ok) {
                foreach ($result->data['items'] ?? [] as $item) {
                    $published = $item['published_at'] ?? null;
                    if (is_string($published) && ($newest === null || $published > $newest)) {
                        $newest = $published;
                    }
                    try {
                        $outcome = $this->storeItem($runId, $source, $item, $rules, $window, false);
                    } catch (\PDOException) {
                        $this->reject($runId, (int) $source['id'], 'malformed', null, null, null);
                        $outcome = 'rejected';
                    }
                    $counts[$outcome]++;
                    $totals[$outcome]++;
                }
            } else {
                $failed++;
            }
            $this->recordIngest($runId, (int) $source['id'], $url, (int) ($result->data['status'] ?? 0), $elapsed, $result->errorCode, [
                'items' => count($result->data['items'] ?? []),
                'saved' => $counts['saved'],
                'rejected' => $counts['rejected'],
                'duplicates' => $counts['duplicate'],
                'newest_at' => $newest,
                'message' => $result->errorMessage,
                'feed_mode' => FeedMode::LIVE_FEEDS,
            ]);
            if ($result->errorCode !== 'feed_budget') {
                $this->markSource((int) $source['id'], $result->ok, $result->data);
            }
        }

        $progress = [
            'articles' => $totals['saved'],
            'duplicates' => $totals['duplicate'],
            'rejected' => $totals['rejected'],
            'failed_sources' => $failed,
            'sources' => count($sources),
            'fixture_sources_skipped' => $fixtureSkipped,
            'window_start' => $window['start']->format('Y-m-d H:i:s.u'),
            'cutoff_at' => $window['cutoff']->format('Y-m-d H:i:s.u'),
            'feed_mode' => FeedMode::LIVE_FEEDS,
        ];
        if ($failed === count($sources) && $auto !== null) {
            $held = $this->db->pdo()->prepare('SELECT COUNT(*) FROM articles a JOIN sources s ON s.id = a.source_id WHERE s.enabled = 1 AND a.published_at BETWEEN ? AND ? AND JSON_UNQUOTE(JSON_EXTRACT(a.metadata_json, \'$.fixture\')) = \'false\'');
            $held->execute([$window['start']->format('Y-m-d H:i:s.u'), $window['cutoff']->format('Y-m-d H:i:s.u')]);
            $count = (int) $held->fetchColumn();
            if ($count > 0) {
                return ['state' => 'succeeded', 'progress' => $progress + ['note' => 'No live feed could be fetched now, so this run uses ' . $count . ' articles collected earlier.']];
            }
        }
        if ($failed === count($sources)) {
            return ['state' => 'failed', 'error' => 'live_feeds_failed', 'progress' => $progress + [
                'note' => 'Every live feed failed. See the feed results for each reason.',
            ]];
        }
        $ok = count($sources) - $failed;
        $progress['note'] = sprintf(
            'Fetched %d of %d live feed%s. %d new article%s stored and %d seen before.%s',
            $ok,
            count($sources),
            count($sources) === 1 ? '' : 's',
            $totals['saved'],
            $totals['saved'] === 1 ? '' : 's',
            $totals['duplicate'],
            $failed > 0 ? ' ' . $failed . ' failed; the rest carried on.' : '',
        );
        return ['state' => 'succeeded', 'progress' => $progress];
    }

    /**
     * Stores recent articles from the enabled live feeds without a run, so long windows keep
     * stories that have since left a feed. Makes no paid calls.
     *
     * @return array{sources:int,failed:int,saved:int}
     */
    public function collect(int $hours, float $budgetSeconds = 15.0): array
    {
        $sources = array_values(array_filter($this->settings->sources(), static fn (array $s): bool => (int) $s['enabled'] === 1 && !FeedMode::isFixtureHost((string) $s['normalized_url'])));
        usort($sources, static fn (array $a, array $b): int => strcmp((string) $a['last_fetch_at'], (string) $b['last_fetch_at']));
        $now = $this->clock->nowUtc();
        $window = ['start' => $now->modify('-' . max(1, $hours) . ' hours'), 'cutoff' => $now->modify('+' . ArticleWindow::CLOCK_TOLERANCE_SECONDS . ' seconds')];
        $rules = $this->settings->exclusions();
        $out = ['sources' => 0, 'failed' => 0, 'saved' => 0];
        $end = microtime(true) + $budgetSeconds;
        foreach ($sources as $source) {
            $remaining = $end - microtime(true);
            if ($remaining < 0.5) {
                break;
            }
            $url = (string) $source['normalized_url'];
            $result = $this->fetchLive($url, ['url' => $url], hash('sha256', 'collect:' . $source['id'] . ':' . $now->format('YmdHi')), min(self::LIVE_FEED_TIMEOUT, $remaining));
            $out['sources']++;
            $this->markSource((int) $source['id'], $result->ok, $result->data);
            if (!$result->ok) {
                $out['failed']++;
                continue;
            }
            foreach ($result->data['items'] ?? [] as $item) {
                if (empty($item['published_at'])) {
                    continue;
                }
                try {
                    if ($this->storeItem(0, $source, $item, $rules, $window, false) === 'saved') {
                        $out['saved']++;
                    }
                } catch (\PDOException) {
                    continue;
                }
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $request */
    private function fetchLive(string $url, array $request, string $key, float $timeout): AdapterResult
    {
        try {
            return $this->adapters->liveFeed()->execute(['url' => $url, 'timeout' => $timeout] + $request, $key);
        } catch (\Throwable) {
            return AdapterResult::blocked('feed_error', 'The feed could not be read.');
        }
    }

    /** @return list<array<string, mixed>> */
    public function feedResultsForRun(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.query_or_url_redacted AS host, i.response_status, i.counts_json, i.elapsed_ms, i.error_code, s.publisher
             FROM ingest_events i LEFT JOIN sources s ON s.id = i.source_id
             WHERE i.run_id = ? AND i.kind = 'feed' ORDER BY i.id"
        );
        $stmt->execute([$runId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['counts'] = json_decode((string) ($row['counts_json'] ?? '{}'), true) ?: [];
        }
        unset($row);
        return $rows;
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $item
     * @param list<array<string, mixed>> $rules
     * @param array{start:\DateTimeImmutable,cutoff:\DateTimeImmutable} $window
     */
    private function storeItem(int $runId, array $source, array $item, array $rules, array $window, bool $fixture): string
    {
        if (($item['url'] ?? '') === '' || ($item['title'] ?? '') === '') {
            $this->reject($runId, (int) $source['id'], 'malformed', null, null, null);
            return 'rejected';
        }
        $blocked = $this->exclusions->evaluate($item['title'] . ' ' . ($item['summary'] ?? ''), $rules);
        try {
            $url = $this->canonical->normalise((string) $item['url']);
            $hash = $this->canonical->hash((string) $item['url']);
        } catch (\Throwable) {
            $this->reject($runId, (int) $source['id'], 'malformed', null, null, (string) $item['title']);
            return 'rejected';
        }
        if (!$fixture && (strlen($url) > 1000 || FeedMode::isFixtureHost($url))) {
            $this->reject($runId, (int) $source['id'], 'malformed', null, null, (string) $item['title']);
            return 'rejected';
        }
        if ($blocked['blocked']) {
            $scope = $this->scopeFor($item['title'] . ' ' . ($item['summary'] ?? ''), $rules);
            $this->reject($runId, (int) $source['id'], 'hard_exclusion', $scope, $hash, (string) $item['title']);
            return 'rejected';
        }
        $now = $this->clock->nowUtc();
        if ($fixture && $now < $window['cutoff']) {
            // Fixture feeds are dated from the cutoff, so an early run is judged as if the cutoff had arrived.
            $now = $window['cutoff'];
        }
        $dates = $this->window->classify(
            isset($item['published_at']) ? (is_string($item['published_at']) ? $item['published_at'] : null) : null,
            $window['start'],
            $window['cutoff'],
            $now,
        );
        if (!$dates['accepted']) {
            $this->reject($runId, (int) $source['id'], (string) $dates['reason'], null, $hash, (string) $item['title']);
            return 'rejected';
        }
        $fingerprint = hash('sha256', mb_strtolower($item['title'] . '|' . ($item['summary'] ?? '')));
        $meta = [
            'guid' => isset($item['guid']) ? mb_substr((string) $item['guid'], 0, 500) : null,
            'date_unverified' => $dates['date_unverified'],
            'fixture' => $fixture,
        ];
        $excerpt = !$fixture && is_string($item['excerpt'] ?? null) && mb_strlen($item['excerpt']) > mb_strlen((string) ($item['summary'] ?? '')) ? $item['excerpt'] : null;
        if ($excerpt !== null) {
            $meta['excerpt'] = $excerpt;
        }
        $ins = $this->db->pdo()->prepare(
            'INSERT IGNORE INTO articles (source_id, canonical_url, url_hash, original_url, title, publisher, author, language, published_at, retrieved_at, fingerprint, allowed_excerpt, metadata_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $source['id'], $url, $hash, $item['url'], $item['title'], $source['publisher'],
            isset($item['author']) ? mb_substr((string) $item['author'], 0, 120) : null,
            isset($item['language']) ? mb_substr((string) $item['language'], 0, 16) : null,
            $dates['date_unverified'] ? null : $item['published_at'],
            $this->db->now(), $fingerprint, $item['summary'] ?? null,
            json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
        if ($ins->rowCount() > 0) {
            return 'saved';
        }
        if ($excerpt !== null) {
            $this->db->pdo()->prepare("UPDATE articles SET metadata_json = JSON_SET(COALESCE(metadata_json, '{}'), '$.excerpt', ?) WHERE url_hash = ? AND JSON_EXTRACT(COALESCE(metadata_json, '{}'), '$.excerpt') IS NULL")->execute([$excerpt, $hash]);
        }
        if ($fixture && !$dates['date_unverified']) {
            $this->db->pdo()->prepare(
                'UPDATE articles SET published_at = ?, retrieved_at = ? WHERE url_hash = ?'
            )->execute([$item['published_at'], $this->db->now(), $hash]);
        }
        return 'duplicate';
    }

    /** @param array<string, mixed> $data */
    private function markSource(int $sourceId, bool $ok, array $data): void
    {
        $now = $this->db->now();
        if ($ok) {
            $this->db->pdo()->prepare(
                'UPDATE sources SET last_fetch_at = ?, last_success_at = ?, health = ?, etag = COALESCE(?, etag), last_modified = COALESCE(?, last_modified), updated_at = ? WHERE id = ?'
            )->execute([$now, $now, !empty($data['not_modified']) ? 'not_modified' : 'ok', $data['etag'] ?? null, $data['last_modified'] ?? null, $now, $sourceId]);
            return;
        }
        $this->db->pdo()->prepare('UPDATE sources SET last_fetch_at = ?, health = ?, updated_at = ? WHERE id = ?')
            ->execute([$now, 'error', $now, $sourceId]);
    }

    private function reject(int $runId, int $sourceId, string $reason, ?string $scope, ?string $hash, ?string $title): void
    {
        if ($runId === 0) {
            return;
        }
        $redacted = $title;
        if ($scope === 'spoiler') {
            $redacted = '[redacted]';
        } elseif (is_string($redacted)) {
            $redacted = mb_substr($redacted, 0, 160);
        }
        $this->db->pdo()->prepare(
            'INSERT INTO ingest_rejections (run_id, source_id, reason, scope, url_hash, title_redacted, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$runId, $sourceId, $reason, $scope, $hash, $redacted, $this->db->now()]);
    }

    /** @param list<array<string, mixed>> $rules */
    private function scopeFor(string $haystack, array $rules): ?string
    {
        $text = mb_strtolower($haystack);
        foreach ($rules as $rule) {
            if (isset($rule['enabled']) && !(int) $rule['enabled']) {
                continue;
            }
            if (str_contains($text, mb_strtolower((string) $rule['pattern']))) {
                return (string) $rule['scope'];
            }
        }
        return 'exclusion';
    }

    /** @param array<string, mixed> $counts */
    private function recordIngest(int $runId, int $sourceId, string $url, int $status, int $elapsed, ?string $error, array $counts): void
    {
        $host = parse_url($url, PHP_URL_HOST) ?: 'source';
        $this->db->pdo()->prepare(
            'INSERT INTO ingest_events (run_id, source_id, kind, query_or_url_redacted, response_status, counts_json, elapsed_ms, error_code, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$runId, $sourceId, 'feed', $host, $status, json_encode($counts, JSON_UNESCAPED_SLASHES), $elapsed, $error, $this->db->now()]);
    }

    /** @return array<string, mixed> */
    private function editionForRun(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT e.* FROM editions e JOIN runs r ON r.edition_id = e.id WHERE r.id = ?');
        $stmt->execute([$runId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new \RuntimeException('Edition missing for ingest.');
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

    /**
     * Preview a feed without storing articles.
     *
     * @return array{ok:bool,items:list<array<string,mixed>>,error:?string,fixture:bool}
     */
    public function preview(string $url): array
    {
        $fixture = $this->adapters->useFixtures() && FeedMode::isFixtureHost($url);
        if ($fixture) {
            $result = $this->adapters->feed()->execute([
                'url' => $url,
                'fixture_anchor' => $this->clock->nowUtc()->format('Y-m-d H:i:s'),
            ], hash('sha256', 'preview:' . $url));
        } else {
            $result = $this->fetchLive($url, ['url' => $url], hash('sha256', 'preview:' . $url), RssFeedAdapter::DEFAULT_TIMEOUT);
        }
        if (!$result->ok) {
            return ['ok' => false, 'items' => [], 'error' => $result->errorMessage ?? 'Feed preview failed.', 'fixture' => $fixture];
        }
        return [
            'ok' => true,
            'items' => $result->data['items'] ?? [],
            'error' => null,
            'fixture' => $fixture || !empty($result->data['fixture']),
        ];
    }
}
