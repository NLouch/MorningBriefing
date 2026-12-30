<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\App;
use MorningBrief\Http\Request;
use PHPUnit\Framework\TestCase;

final class AppFlowTest extends TestCase
{
    private App $app;
    private string $csrfCookie = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        $this->app = mb_boot();
        if (!$this->app->auth->ownerExists()) {
            $this->app->auth->createOwner('nik', 'correct-horse-battery');
        }
    }

    protected function tearDown(): void
    {
        mb_close_db($this->app->db);
    }

    public function testUnauthenticatedTodayRedirectsToLogin(): void
    {
        $response = $this->app->handle($this->request('GET', '/'));
        $this->assertSame(303, $response->status);
        $this->assertStringContainsString('/login', $response->headers['Location']);
    }

    public function testFaviconDoesNotResetLogin(): void
    {
        $response = $this->app->handle($this->request('GET', '/favicon.ico'));
        $this->assertSame(204, $response->status);
    }

    public function testRepeatedLoginFormKeepsExistingCsrfCookie(): void
    {
        $first = $this->app->handle($this->request('GET', '/login', [], [
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $first->status);
        $token = hash_hmac('sha256', $this->csrfCookie, (string) $this->app->config['key']);
        $this->assertStringContainsString($token, $first->body);
        $second = $this->app->handle(new Request('GET', '/login', ['next' => '/favicon.ico'], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'GET',
        ], [
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $second->status);
        $this->assertStringContainsString($token, $second->body);
    }

    public function testLoginAndEmptyToday(): void
    {
        $token = hash_hmac('sha256', $this->csrfCookie, (string) $this->app->config['key']);
        $login = $this->app->handle($this->request('POST', '/login', [
            'username' => 'nik',
            'password' => 'correct-horse-battery',
            '_csrf' => $token,
            'next' => '/',
        ], ['mb_csrf' => $this->csrfCookie]));
        $this->assertSame(303, $login->status);
        $session = $this->app->auth->issueSession(1);
        $today = $this->app->handle($this->request('GET', '/', [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $today->status);
        $this->assertStringContainsString('The first edition is not published yet', $today->body);
        $this->assertStringNotContainsString('Play episode', $today->body);
    }

    public function testSchedulerDoesNotDuplicateStandardEdition(): void
    {
        $schedule = $this->app->settings->schedule();
        $this->assertNotNull($schedule);
        $first = $this->app->scheduler->enqueueStandard((int) $schedule['id'], '2026-12-28', $schedule);
        $second = $this->app->scheduler->enqueueStandard((int) $schedule['id'], '2026-12-28', $schedule);
        $this->assertNotNull($first);
        $this->assertNull($second);
    }

    public function testWorkerStopsBeforePublishingAFauxEdition(): void
    {
        $schedule = $this->app->settings->schedule();
        $existing = $this->app->db->pdo()->query("SELECT id FROM editions WHERE local_date = '2026-12-27'")->fetchColumn();
        if (!$existing) {
            $this->app->scheduler->enqueueStandard((int) $schedule['id'], '2026-12-27', $schedule);
        }
        $this->app->worker->run(10);
        $published = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM episodes WHERE status = 'published'")->fetchColumn();
        $this->assertSame(0, $published);
        $run = $this->app->db->pdo()->query('SELECT state FROM runs ORDER BY id DESC LIMIT 1')->fetch();
        $this->assertNotSame('published', $run['state']);
    }

    public function testInvalidFeedTokenIsNotFound(): void
    {
        $response = $this->app->handle($this->request('GET', '/podcast/not-a-real-token/feed.xml'));
        $this->assertSame(404, $response->status);
    }

    public function testIssuedFeedIsEmptyUntilPublication(): void
    {
        $issued = $this->app->feed->issue();
        $response = $this->app->handle($this->request('GET', '/podcast/' . $issued['token'] . '/feed.xml'));
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('<rss', $response->body);
        $this->assertStringNotContainsString('<item>', $response->body);
    }

    public function testAdminDashboardRequiresAuthAndShowsRealZeros(): void
    {
        $session = $this->app->auth->issueSession(1);
        $response = $this->app->handle($this->request('GET', '/admin', [], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('Today’s edition', $response->body);
        $this->assertStringContainsString('07:00', $response->body);
        $this->assertStringContainsString('Run worker now', $response->body);
    }

    public function testDashboardWorkerPassProcessesAQueuedRunAndDoesNotPublish(): void
    {
        $schedule = $this->app->settings->schedule();
        $this->assertNotNull($schedule);
        $created = $this->app->scheduler->enqueueStandard((int) $schedule['id'], '2026-12-26', $schedule, 'review');
        $this->assertNotNull($created);

        $token = hash_hmac('sha256', $this->csrfCookie, (string) $this->app->config['key']);
        $session = $this->app->auth->issueSession(1);
        $response = $this->app->handle($this->request('POST', '/admin/worker', [
            '_csrf' => $token,
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(303, $response->status);
        $this->assertStringContainsString('/admin?', $response->headers['Location']);
        $this->assertStringContainsString('processed=', $response->headers['Location']);

        $run = $this->app->db->pdo()->prepare('SELECT state, current_stage FROM runs WHERE public_id = ?');
        $run->execute([$created['public_id']]);
        $row = $run->fetch();
        $this->assertNotSame('queued', $row['state']);
        $this->assertNotSame('published', $row['state']);
        $published = (int) $this->app->db->pdo()->query("SELECT COUNT(*) FROM episodes WHERE status = 'published'")->fetchColumn();
        $this->assertSame(0, $published);

        $notice = $this->app->handle(new Request('GET', '/admin', ['processed' => '2', 'created' => '0'], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'GET',
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $notice->status);
        $this->assertStringContainsString('The worker processed 2 stages.', $notice->body);
    }

    public function testGenerateEpisodeCreatesAReviewRunWhenTodayAlreadyExists(): void
    {
        $schedule = $this->app->settings->schedule();
        $this->assertNotNull($schedule);
        $localDate = $this->app->clock->nowIn((string) $schedule['timezone'])->format('Y-m-d');
        $this->app->scheduler->enqueueStandard((int) $schedule['id'], $localDate, $schedule, 'run');
        $before = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM runs')->fetchColumn();

        $token = hash_hmac('sha256', $this->csrfCookie, (string) $this->app->config['key']);
        $session = $this->app->auth->issueSession(1);
        $response = $this->app->handle($this->request('POST', '/admin/runs', [
            '_csrf' => $token,
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(303, $response->status);
        $this->assertStringContainsString('created=1', $response->headers['Location']);
        $after = (int) $this->app->db->pdo()->query('SELECT COUNT(*) FROM runs')->fetchColumn();
        $this->assertSame($before + 1, $after);

        $latest = $this->app->db->pdo()->query('SELECT r.mode, r.state, e.edition_type FROM runs r JOIN editions e ON e.id = r.edition_id ORDER BY r.id DESC LIMIT 1')->fetch();
        $this->assertSame('review', $latest['mode']);
        $this->assertSame('queued', $latest['state']);
        $this->assertSame('special', $latest['edition_type']);

        $page = $this->app->handle(new Request('GET', '/admin/runs', ['created' => '1'], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'GET',
        ], [
            'mb_session' => $session,
            'mb_csrf' => $this->csrfCookie,
        ]));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Created a review run', $page->body);
        $this->assertStringContainsString('special', $page->body);
        $this->assertStringContainsString('UTC', $page->body);
    }

    /** @param array<string, mixed> $post @param array<string, string> $cookies */
    private function request(string $method, string $path, array $post = [], array $cookies = []): Request
    {
        return new Request($method, $path, [], $post, ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => $method], $cookies);
    }
}
