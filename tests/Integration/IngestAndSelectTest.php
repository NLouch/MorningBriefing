<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\App;
use MorningBrief\Http\Request;
use PHPUnit\Framework\TestCase;

final class IngestAndSelectTest extends TestCase
{
    private App $app;
    private string $csrfCookie = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        $this->app = mb_boot();
        if (!$this->app->auth->ownerExists()) {
            $this->app->auth->createOwner('nik', 'correct-horse-battery');
        }
    }

    public function testFixtureIngestSelectsStoriesAndDoesNotPublish(): void
    {
        $now = $this->app->db->now();
        $this->app->db->pdo()->exec("UPDATE topics SET enabled = 1, updated_at = UTC_TIMESTAMP(6)");
        foreach (['https://news.example.test/rss.xml', 'https://desk.example.test/rss.xml'] as $url) {
            $host = parse_url($url, PHP_URL_HOST);
            $this->app->db->pdo()->prepare(
                'INSERT INTO sources (normalized_url, source_type, host, publisher, enabled, health, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 1, ?, ?, ?)'
            )->execute([$url, 'rss', $host, $host, 'unknown', $now, $now]);
        }

        $schedule = $this->app->settings->schedule();
        $this->assertNotNull($schedule);
        $created = $this->app->scheduler->enqueueStandard((int) $schedule['id'], '2026-11-15', $schedule, 'review');
        $this->assertNotNull($created);
        $this->app->worker->run(15);

        $titles = $this->app->db->pdo()->query('SELECT title FROM articles')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('Fixture council opens new library wing', $titles);
        $this->assertContains('Fixture rail timetable consultation opens', $titles);
        $this->assertNotContains('Weekend sports results round-up', $titles);
        $this->assertNotContains('Fixture stale notice from last week', $titles);
        $this->assertNotContains('Fixture item dated after the edition cutoff', $titles);

        $library = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM articles WHERE canonical_url = 'https://news.example.test/library'")->fetchColumn();
        $this->assertSame(1, $library);

        $railStories = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM stories WHERE canonical_title = 'Fixture rail timetable consultation opens'")->fetchColumn();
        $this->assertSame(1, $railStories);
        $railLinks = (int) $this->app->db->pdo()->query(
            "SELECT COUNT(*) FROM story_articles sa JOIN stories s ON s.id = sa.story_id WHERE s.canonical_title = 'Fixture rail timetable consultation opens'"
        )->fetchColumn();
        $this->assertSame(2, $railLinks);

        $reported = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM stories WHERE last_reported_at IS NOT NULL')->fetchColumn();
        $this->assertSame(0, $reported);
        $published = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM episodes WHERE status = 'published'")->fetchColumn();
        $this->assertSame(0, $published);

        $run = $this->app->db->pdo()->prepare('SELECT id, state, current_stage, public_id FROM runs WHERE public_id = ?');
        $run->execute([$created['public_id']]);
        $row = $run->fetch();
        $this->assertNotSame('published', $row['state']);
        $this->assertSame('artwork', $row['current_stage']);
        $assembly = $this->app->assemble->assemblyForRun((int) $row['id']);
        $this->assertNotNull($assembly);
        $this->assertGreaterThan(1200, (int) $assembly['duration_ms']);
        $scripts = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM scripts WHERE run_id = ' . (int) $row['id'])->fetchColumn();
        $this->assertSame(1, $scripts);
        $clips = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ' . (int) $row['id'] . ' AND s.clip_artifact_id IS NOT NULL')->fetchColumn();
        $segments = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ' . (int) $row['id'])->fetchColumn();
        $this->assertGreaterThan(0, $clips);
        $this->assertSame($segments, $clips);
        $segment = (string) $this->app->db->pdo()->query('SELECT display_text FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id = ' . (int) $row['id'] . ' AND s.claim_ids_json IS NOT NULL AND s.claim_ids_json <> \'[]\' ORDER BY s.id LIMIT 1')->fetchColumn();
        $this->assertStringContainsString('According to the stored fixture claim:', $segment);
        $packets = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM research_packets WHERE run_id = ' . (int) $row['id'])->fetchColumn();
        $this->assertGreaterThan(0, $packets);
        $claim = (string) $this->app->db->pdo()->query('SELECT text FROM claims WHERE run_id = ' . (int) $row['id'] . ' ORDER BY id LIMIT 1')->fetchColumn();
        $this->assertStringContainsString('Fixture source states:', $claim);
        $invented = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM claim_sources cs JOIN articles a ON a.id = cs.article_id JOIN claims c ON c.id = cs.claim_id WHERE c.run_id = " . (int) $row['id'] . " AND a.canonical_url NOT LIKE 'https://%.example.test/%'")->fetchColumn();
        $this->assertSame(0, $invented);

        $selections = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM selections WHERE run_id = ' . (int) $row['id'])->fetchColumn();
        $this->assertGreaterThan(0, $selections);

        $spoiler = $this->app->db->pdo()->prepare("SELECT title_redacted FROM ingest_rejections WHERE run_id = ? AND reason = 'hard_exclusion'");
        $spoiler->execute([(int) $row['id']]);
        $this->assertSame('[redacted]', $spoiler->fetchColumn());

        $session = $this->app->auth->issueSession(1);
        $studio = $this->app->handle($this->request('GET', '/admin/editor', [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $studio->status);
        $this->assertStringContainsString('Fixture rail timetable consultation opens', $studio->body);
        $this->assertStringContainsString('synthetic feeds', $studio->body);
        $this->assertStringContainsString('Research claims', $studio->body);
        $this->assertStringContainsString('Synthetic fixture material', $studio->body);
        $this->assertStringContainsString('Fixture script', $studio->body);
        $this->assertStringContainsString('According to the stored fixture claim:', $studio->body);
        $this->assertStringContainsString('Fixture audio', $studio->body);
        $this->assertStringContainsString('labelled fixture tones', $studio->body);
        $this->assertStringContainsString('Fixture assembly', $studio->body);
        $this->assertStringContainsString('cannot become a published edition', $studio->body);
        $this->assertStringNotContainsString('Play episode', $studio->body);

        $assembled = $this->app->handle($this->request('GET', '/admin/assemblies/' . (int) $assembly['id'], [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $assembled->status);
        $this->assertSame('audio/wav', $assembled->headers['Content-Type']);
        $this->assertNotNull($assembled->file);
        $this->assertSame('RIFF', substr((string) file_get_contents((string) $assembled->file), 0, 4));
        $guestAssembly = $this->app->handle($this->request('GET', '/admin/assemblies/' . (int) $assembly['id']));
        $this->assertSame(303, $guestAssembly->status);

        $clipId = (int) $this->app->db->pdo()->query('SELECT clip_artifact_id FROM segments WHERE clip_artifact_id IS NOT NULL ORDER BY id LIMIT 1')->fetchColumn();
        $this->assertGreaterThan(0, $clipId);
        $clip = $this->app->handle($this->request('GET', '/admin/clips/' . $clipId, [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $clip->status);
        $this->assertSame('audio/wav', $clip->headers['Content-Type']);
        $this->assertNotNull($clip->file);
        $this->assertSame('RIFF', substr((string) file_get_contents((string) $clip->file), 0, 4));
        $guest = $this->app->handle($this->request('GET', '/admin/clips/' . $clipId));
        $this->assertSame(303, $guest->status);

        $today = $this->app->handle($this->request('GET', '/', [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertStringContainsString('The first edition is not published yet', $today->body);
    }

    public function testManualExcludeIsAuditedAndHardPolicyBlocksInclude(): void
    {
        $runId = (int) $this->app->db->pdo()->query('SELECT id FROM runs WHERE id IN (SELECT run_id FROM selections) ORDER BY id DESC LIMIT 1')->fetchColumn();
        if ($runId === 0) {
            $this->testFixtureIngestSelectsStoriesAndDoesNotPublish();
            $runId = (int) $this->app->db->pdo()->query('SELECT id FROM runs WHERE id IN (SELECT run_id FROM selections) ORDER BY id DESC LIMIT 1')->fetchColumn();
        }
        $this->assertGreaterThan(0, $runId);
        $selection = $this->app->db->pdo()->query('SELECT id, story_id FROM selections WHERE run_id = ' . $runId . ' AND included = 1 ORDER BY `rank` LIMIT 1')->fetch();
        $this->assertNotFalse($selection);

        $token = hash_hmac('sha256', $this->csrfCookie, (string) $this->app->config['key']);
        $session = $this->app->auth->issueSession(1);
        $exclude = $this->app->handle($this->request('POST', '/admin/editor', [
            '_csrf' => $token,
            'selection_id' => (string) $selection['id'],
            'action' => 'exclude',
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(303, $exclude->status);
        $included = (int) $this->app->db->pdo()->query('SELECT included FROM selections WHERE id = ' . (int) $selection['id'])->fetchColumn();
        $this->assertSame(0, $included);
        $audit = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM audit_events WHERE event = 'selection.exclude'")->fetchColumn();
        $this->assertGreaterThan(0, $audit);

        $this->app->db->pdo()->prepare('UPDATE stories SET canonical_title = ?, summary = ? WHERE id = ?')
            ->execute(['Weekend sports results round-up', 'spoiler fixture', $selection['story_id']]);
        $include = $this->app->handle($this->request('POST', '/admin/editor', [
            '_csrf' => $token,
            'selection_id' => (string) $selection['id'],
            'action' => 'include',
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $include->status);
        $this->assertStringContainsString('Hard policy still excludes this story', $include->body);
        $stillOut = (int) $this->app->db->pdo()->query('SELECT included FROM selections WHERE id = ' . (int) $selection['id'])->fetchColumn();
        $this->assertSame(0, $stillOut);
    }

    public function testSourcePreviewUsesFixtureAndDoesNotStoreArticles(): void
    {
        $before = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM articles')->fetchColumn();
        $token = hash_hmac('sha256', $this->csrfCookie, (string) $this->app->config['key']);
        $session = $this->app->auth->issueSession(1);
        $preview = $this->app->handle($this->request('POST', '/admin/sources', [
            '_csrf' => $token,
            'preview_url' => 'https://news.example.test/rss.xml',
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $preview->status);
        $this->assertStringContainsString('synthetic fixture material', $preview->body);
        $this->assertStringContainsString('Fixture council opens new library wing', $preview->body);
        $after = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM articles')->fetchColumn();
        $this->assertSame($before, $after);
    }

    /** @param array<string, mixed> $post @param array<string, string> $cookies */
    private function request(string $method, string $path, array $post = [], array $cookies = []): Request
    {
        return new Request($method, $path, [], $post, ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => $method], $cookies);
    }
}
