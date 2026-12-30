<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\App;
use MorningBrief\Application\IngestService;
use MorningBrief\Domain\Security\SsrfGuard;
use MorningBrief\Http\Request;
use MorningBrief\Http\Response;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Http\SafeHttpClient;
use PDO;
use PHPUnit\Framework\TestCase;

final class LiveFeedRunTest extends TestCase
{
    private const CSRF = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private App $app;
    private PDO $pdo;
    private int $firstRun = 0;
    /** @var array<string, string> */
    private array $feeds = [];
    /** @var list<string> */
    private array $fetched = [];
    private float $delay = 0.0;
    /** @var list<string> */
    private array $enabledTopics = [];

    protected function setUp(): void
    {
        // 02:00 Europe/London, before the default 04:30 cutoff.
        $this->app = $this->boot('2026-12-01 02:00:00');
        $this->pdo = $this->app->db->pdo();
        $this->pdo->exec("UPDATE runs SET state = 'cancelled' WHERE state IN ('queued', 'running', 'waiting_retry')");
        $this->firstRun = (int) $this->pdo->query('SELECT COALESCE(MAX(id), 0) FROM runs')->fetchColumn();
        $this->enabledTopics = $this->pdo->query('SELECT id FROM topics WHERE enabled = 1')->fetchAll(PDO::FETCH_COLUMN);
        $this->pdo->exec('UPDATE topics SET enabled = 0');
        if ((int) $this->pdo->query("SELECT COUNT(*) FROM sources WHERE host = 'news.example.test'")->fetchColumn() === 0) {
            $this->pdo->exec("INSERT INTO sources (normalized_url, host, publisher, enabled, created_at, updated_at) VALUES ('https://news.example.test/rss.xml', 'news.example.test', 'news.example.test', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))");
        }
    }

    protected function tearDown(): void
    {
        $runs = 'SELECT id FROM runs WHERE id > ' . $this->firstRun;
        $pdo = $this->pdo;
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $runIds = implode(',', $pdo->query($runs)->fetchAll(PDO::FETCH_COLUMN) ?: [0]);
        $storyIds = implode(',', $pdo->query("SELECT story_id FROM story_updates WHERE run_id IN ({$runIds})")->fetchAll(PDO::FETCH_COLUMN) ?: [0]);
        foreach (['stage_runs', 'ingest_events', 'ingest_rejections', 'selections', 'story_updates'] as $table) {
            $pdo->exec("DELETE FROM {$table} WHERE run_id IN ({$runIds})");
        }
        $pdo->exec("DELETE FROM story_articles WHERE article_id IN (SELECT id FROM (SELECT id FROM articles WHERE canonical_url LIKE 'https://live.example/%') a)");
        $pdo->exec("DELETE st FROM story_topics st JOIN stories s ON s.id = st.story_id WHERE s.id IN ({$storyIds}) AND NOT EXISTS (SELECT 1 FROM story_articles sa WHERE sa.story_id = s.id)");
        $pdo->exec("DELETE s FROM stories s WHERE s.id IN ({$storyIds}) AND NOT EXISTS (SELECT 1 FROM story_updates u WHERE u.story_id = s.id)");
        $pdo->exec("DELETE FROM articles WHERE canonical_url LIKE 'https://live.example/%'");
        $pdo->exec("DELETE t FROM source_topics t JOIN sources s ON s.id = t.source_id WHERE s.host LIKE '%.live.example'");
        $pdo->exec("DELETE FROM sources WHERE host LIKE '%.live.example'");
        $pdo->exec("DELETE e FROM editions e JOIN runs r ON r.edition_id = e.id WHERE r.id IN ({$runIds})");
        $pdo->exec("DELETE FROM runs WHERE id IN ({$runIds})");
        $pdo->exec('UPDATE topics SET enabled = 0');
        if ($this->enabledTopics !== []) {
            $pdo->exec('UPDATE topics SET enabled = 1 WHERE id IN (' . implode(',', array_map('intval', $this->enabledTopics)) . ')');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        mb_close_db($this->app->db);
    }

    private function boot(string $now, array $overrides = []): App
    {
        $config = array_replace_recursive(mb_boot()->config, $overrides);
        $guard = new SsrfGuard(static fn (): array => ['93.184.216.34']);
        $http = new SafeHttpClient($guard, 5, 500_000, function (string $url): array {
            $this->fetched[] = $url;
            if ($this->delay > 0) {
                usleep((int) ($this->delay * 1_000_000));
            }
            return isset($this->feeds[$url])
                ? ['status' => 200, 'headers' => ['etag' => '"v1"'], 'body' => $this->feeds[$url]]
                : ['status' => 500, 'headers' => [], 'body' => ''];
        });
        $app = new App($config, $http, new Clock(new \DateTimeImmutable($now, new \DateTimeZone('UTC'))));
        if (!$app->auth->ownerExists()) {
            $app->auth->createOwner('nik', 'correct-horse-battery');
        }
        return $app;
    }

    /** @param list<array{0:string,1:string,2:?string}> $items */
    private function rss(array $items): string
    {
        $xml = '<?xml version="1.0"?><rss version="2.0"><channel><title>Live</title>';
        foreach ($items as [$title, $slug, $date]) {
            $xml .= '<item><title>' . htmlspecialchars($title) . '</title><link>https://live.example/' . $slug . '?utm_source=rss</link>'
                . '<description>Details about ' . htmlspecialchars($title) . '.</description>'
                . '<author>' . str_repeat('a', 200) . '</author>'
                . ($date !== null ? '<pubDate>' . $date . '</pubDate>' : '') . '</item>';
        }
        return $xml . '</channel></rss>';
    }

    /** @param array<string, mixed> $post */
    private function call(string $method, string $path, array $post = [], array $query = [], ?App $app = null): Response
    {
        $app ??= $this->app;
        if ($method === 'POST') {
            $post['_csrf'] = hash_hmac('sha256', self::CSRF, (string) $app->config['key']);
        }
        return $app->handle(new Request($method, $path, $query, $post, ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => $method], [
            'mb_session' => $app->auth->issueSession(1),
            'mb_csrf' => self::CSRF,
        ]));
    }

    /** @return array<string, mixed> */
    private function latestRun(): array
    {
        return $this->pdo->query('SELECT r.*, e.cutoff_at FROM runs r JOIN editions e ON e.id = r.edition_id ORDER BY r.id DESC LIMIT 1')->fetch();
    }

    private function sourceId(string $host): int
    {
        return (int) $this->pdo->query("SELECT id FROM sources WHERE host = '{$host}'")->fetchColumn();
    }

    public function testLiveFeedRunStopsAfterSelection(): void
    {
        $this->assertStringContainsString('no_live_feeds=1', $this->call('POST', '/admin/runs/live')->headers['Location']);

        $good = 'https://good.live.example/rss';
        $topic = (int) $this->pdo->query("SELECT id FROM topics WHERE slug = 'smart-home'")->fetchColumn();
        $this->pdo->exec("UPDATE topics SET enabled = 1 WHERE id = {$topic}");
        $this->assertSame(303, $this->call('POST', '/admin/sources', ['url' => $good, 'publisher' => 'Good Paper', 'enabled' => '1', 'topics' => [(string) $topic]])->status);
        $this->call('POST', '/admin/sources', ['url' => 'https://broken.live.example/rss', 'publisher' => 'Broken Paper', 'enabled' => '1']);
        $this->call('POST', '/admin/sources', ['url' => 'https://off.live.example/rss', 'publisher' => 'Off Paper']);
        $this->assertSame([$topic], $this->app->settings->sourceTopics()[$this->sourceId('good.live.example')]);

        $long = 'Harbour bridge ' . str_repeat('repairs ', 40);
        $this->feeds[$good] = $this->rss([
            ['Ferry strike ends early', 'ferry', 'Tue, 01 Dec 2026 01:00:00 GMT'],
            ['Ferry strike ends early', 'ferry-copy', 'Tue, 01 Dec 2026 01:10:00 GMT'],
            [$long, 'bridge', 'Tue, 01 Dec 2026 00:30:00 GMT'],
            ['Marvel finale explained', 'spoiler', 'Tue, 01 Dec 2026 00:20:00 GMT'],
            ['Old announcement', 'old', 'Sat, 28 Nov 2026 00:00:00 GMT'],
            ['Scheduled for later', 'later', 'Tue, 01 Dec 2026 03:30:00 GMT'],
            ['Undated notice', 'undated', null],
        ]);
        $this->feeds['https://off.live.example/rss'] = $this->rss([['Hidden', 'hidden', 'Tue, 01 Dec 2026 01:00:00 GMT']]);

        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM articles')->fetchColumn();
        $preview = $this->call('POST', '/admin/sources', ['preview_url' => $good]);
        $this->assertStringContainsString('Live feed: 7 items found', $preview->body);
        $this->assertStringContainsString('href="https://live.example/ferry?utm_source=rss"', $preview->body);
        $failed = $this->call('POST', '/admin/sources', ['preview_url' => 'https://broken.live.example/rss']);
        $this->assertStringContainsString('Feed preview failed: The feed server answered with HTTP 500.', $failed->body);
        $this->assertSame($before, (int) $this->pdo->query('SELECT COUNT(*) FROM articles')->fetchColumn());
        $this->fetched = [];

        $this->assertStringContainsString('created=live-early', $this->call('POST', '/admin/runs/live')->headers['Location']);
        $run = $this->latestRun();
        $id = (int) $run['id'];
        $this->assertSame('live_feeds', $run['feed_mode']);
        $this->assertSame('2026-12-01 02:00:00.000000', $run['cutoff_at']);

        $this->app->worker->run(20);
        $this->assertSame([$good, 'https://broken.live.example/rss'], $this->fetched);
        $run = $this->latestRun();
        $this->assertSame('awaiting_approval', $run['state']);
        $this->assertSame('select', $run['current_stage']);
        $stages = $this->pdo->query("SELECT stage_key, error_summary FROM stage_runs WHERE run_id = {$id} ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame(['plan', 'ingest', 'discover', 'select'], array_keys($stages));
        $this->assertStringContainsString('1 failed', (string) $stages['ingest']);
        foreach ($stages as $summary) {
            $this->assertStringNotContainsStringIgnoringCase('fixture', (string) $summary);
        }

        $cards = $this->app->selection->cardsForRun($id);
        $titles = array_column($cards, 'canonical_title');
        $this->assertContains('Ferry strike ends early', $titles);
        $this->assertCount(2, $cards);
        foreach ($cards as $card) {
            $this->assertSame(1, (int) $card['included']);
            $this->assertStringContainsString('mapped from the feed', $card['reasons']['reasons'][0]);
        }
        $ferry = $cards[array_search('Ferry strike ends early', $titles, true)];
        $this->assertCount(2, $ferry['articles']);

        $rejections = $this->pdo->query("SELECT reason, title_redacted FROM ingest_rejections WHERE run_id = {$id}")->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame('[redacted]', $rejections['hard_exclusion']);
        $this->assertSame('Old announcement', $rejections['outside_lookback']);
        $this->assertSame('Scheduled for later', $rejections['future_dated']);

        foreach (['/admin/editor', '/admin/runs/' . $run['public_id']] as $path) {
            $body = $this->call('GET', $path)->body;
            $this->assertStringContainsString('Live-feed run · real news', $body);
            $this->assertStringContainsString('only goes as far as selection', $body);
            $this->assertStringContainsString('href="https://live.example/ferry?utm_source=rss"', $body);
            $this->assertStringContainsString('Failed · Broken Paper', $body);
            $this->assertStringNotContainsStringIgnoringCase('fixture', $body, $path);
        }

        // A stray later stage is refused even on a worker in live mode with credentials.
        $live = $this->boot('2026-12-01 02:00:00', ['mode' => 'production', 'adapter_mode' => 'live', 'providers' => [
            'openai' => ['api_key' => 'k', 'research_model' => 'm'],
            'elevenlabs' => ['api_key' => 'k', 'model' => 'm'],
        ]]);
        $this->assertSame('live_feeds_not_publishable', $live->publish->publish(['run_id' => $id])['error']);
        $this->pdo->exec("UPDATE runs SET state = 'running' WHERE id = {$id}");
        $this->pdo->exec("INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state) VALUES ({$id}, 'research', 'edition', 1, 'pending')");
        $live->worker->run(5);
        $this->assertSame('live_feeds_selection_only', $this->latestRun()['error_code']);
        foreach (['research_packets', 'scripts', 'claims'] as $table) {
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table} WHERE run_id = {$id}")->fetchColumn());
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM episodes WHERE edition_id = ' . (int) $run['edition_id'])->fetchColumn());
        mb_close_db($live->db);

        // A fixture run on the same day neither fetches real feeds nor selects their articles.
        $this->fetched = [];
        $schedule = $this->app->settings->schedule();
        $fixture = $this->app->scheduler->enqueueManualReview((int) $schedule['id'], '2026-12-01', $schedule);
        $fixtureId = (int) $fixture['run_id'];
        $this->assertSame('fixture', $this->latestRun()['feed_mode']);
        $this->assertSame('succeeded', $this->app->ingest->ingest(['run_id' => $fixtureId, 'feed_mode' => 'fixture'])['state']);
        $this->app->selection->select(['run_id' => $fixtureId, 'feed_mode' => 'fixture']);
        $this->assertSame([], $this->fetched);
        $fixtureCards = $this->app->selection->cardsForRun($fixtureId);
        $this->assertNotSame([], $fixtureCards);
        foreach ($fixtureCards as $card) {
            foreach ($card['articles'] as $article) {
                $this->assertStringContainsString('example.test', $article['canonical_url']);
            }
        }
        $this->assertStringContainsString('Fixture mode is on', $this->call('GET', '/admin/editor')->body);
    }

    public function testAfterCutoffAndBudgetAndAllFailed(): void
    {
        $app = $this->boot('2026-12-01 09:00:00');
        $schedule = $app->settings->schedule();
        foreach (['a', 'b', 'c'] as $name) {
            $url = "https://{$name}.live.example/rss";
            $this->call('POST', '/admin/sources', ['url' => $url, 'enabled' => '1'], [], $app);
            $this->feeds[$url] = $this->rss([["Story {$name} in the morning", $name, 'Tue, 01 Dec 2026 03:00:00 GMT'], ["Afternoon {$name}", $name . 'pm', 'Tue, 01 Dec 2026 08:00:00 GMT']]);
        }
        $created = $app->scheduler->enqueueLiveFeeds((int) $schedule['id'], '2026-12-01', $schedule);
        $this->assertFalse($created['early']);
        $this->assertSame('2026-12-01 04:30:00.000000', $this->latestRun()['cutoff_at']);

        $this->delay = 0.7;
        $ingest = new IngestService($app->db, $app->settings, $app->adapters, $app->clock, liveBudgetSeconds: 1.0);
        $result = $ingest->ingest(['run_id' => $created['run_id'], 'feed_mode' => 'live_feeds']);
        $this->assertSame('succeeded', $result['state']);
        $this->assertSame(1, $result['progress']['articles']);
        $this->assertSame(2, $result['progress']['failed_sources']);
        $codes = array_column($ingest->feedResultsForRun((int) $created['run_id']), 'error_code');
        $this->assertSame([null, 'feed_budget', 'feed_budget'], $codes);
        $reasons = $this->pdo->query('SELECT reason FROM ingest_rejections WHERE run_id = ' . (int) $created['run_id'])->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['after_cutoff'], $reasons);

        $this->delay = 0.0;
        $this->feeds = [];
        $app->worker->run(20);
        $run = $this->latestRun();
        $this->assertSame('failed', $run['state']);
        $this->assertSame('live_feeds_failed', $run['error_code']);
        mb_close_db($app->db);
    }

    public function testSourcesCanBeEditedAndDisabled(): void
    {
        $this->call('POST', '/admin/sources', ['url' => 'https://edit.live.example/rss']);
        $id = $this->sourceId('edit.live.example');
        $topic = (int) $this->pdo->query('SELECT id FROM topics ORDER BY id LIMIT 1')->fetchColumn();
        $this->call('POST', '/admin/sources', ['edit_id' => (string) $id, 'url' => 'https://edit.live.example/atom', 'publisher' => 'Edited', 'enabled' => '1', 'topics' => [(string) $topic, '999999']]);
        $row = $this->pdo->query("SELECT * FROM sources WHERE id = {$id}")->fetch();
        $this->assertSame(['https://edit.live.example/atom', 'Edited', 1], [$row['normalized_url'], $row['publisher'], (int) $row['enabled']]);
        $this->assertSame([$topic], $this->app->settings->sourceTopics()[$id]);

        $swap = $this->call('POST', '/admin/sources', ['edit_id' => (string) $id, 'url' => 'https://other.example.test/rss']);
        $this->assertStringContainsString('error=kind', $swap->headers['Location']);
        $private = $this->call('POST', '/admin/sources', ['url' => 'http://127.0.0.1/rss']);
        $this->assertStringContainsString('error=invalid', $private->headers['Location']);

        $this->call('POST', '/admin/sources', ['toggle_id' => (string) $id]);
        $this->assertSame(0, (int) $this->pdo->query("SELECT enabled FROM sources WHERE id = {$id}")->fetchColumn());
        $this->assertStringContainsString('Live feed · disabled', $this->call('GET', '/admin/sources')->body);
    }
}
