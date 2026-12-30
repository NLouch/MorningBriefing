<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\App;
use MorningBrief\Http\AdminUi;
use MorningBrief\Http\Request;
use PHPUnit\Framework\TestCase;

final class UiLayoutTest extends TestCase
{
    private const BASE = '/projects/MorningBriefing-staging';
    private App $app;
    private array $cookies;

    protected function setUp(): void
    {
        $this->app = mb_boot(['base_path' => self::BASE]);
        if (!$this->app->auth->ownerExists()) {
            $this->app->auth->createOwner('nik', 'correct-horse-battery');
        }
        $this->cookies = ['mb_session' => $this->app->auth->issueSession(1), 'mb_csrf' => str_repeat('b', 64)];
    }

    protected function tearDown(): void
    {
        mb_close_db($this->app->db);
    }

    public function testEveryNewsroomPageHasAHeaderAndOpensItsSection(): void
    {
        foreach (AdminUi::MENU as $section => $group) {
            foreach ($group['items'] as [$path]) {
                $body = $this->page($path);
                $this->assertStringContainsString('class="page-header', $body, $path);
                $this->assertStringContainsString('<div class="collapse show" id="nav-' . $section . '">', $body, $path);
                $this->assertStringContainsString('href="' . self::BASE . $path . '" aria-current="page"', $body, $path);
                $this->assertSafeAssets($body, $path);
            }
        }
    }

    public function testListenerPagesUseTheAppShell(): void
    {
        foreach (['/', '/episodes', '/stories', '/feed'] as $path) {
            $body = $this->page($path);
            $this->assertStringContainsString('class="tabbar', $body, $path);
            $this->assertStringContainsString('data-theme-toggle', $body, $path);
            $this->assertSafeAssets($body, $path);
        }
        $this->assertSafeAssets($this->page('/login', []), '/login');
    }

    public function testDashboardChartsOrEmptyStates(): void
    {
        $body = $this->page('/admin');
        foreach (['Spending over time', 'Budget usage', 'Run history', 'Episode durations', 'Cost per run', 'Where money goes'] as $title) {
            $this->assertStringContainsString($title, $body);
        }
        $this->assertSame(6, substr_count($body, 'data-chart="') + substr_count($body, 'class="chart-empty"') - (str_contains($body, 'No run yet.') ? 1 : 0));
        $this->assertSame(str_contains($body, 'data-chart="'), str_contains($body, 'chart.umd.min.js'));
    }

    public function testChildPagesHighlightTheirParent(): void
    {
        $here = AdminUi::current('admin/finish-confirm');
        $this->assertSame(['production', 'runs', true], [$here['section'], $here['item'], $here['child']]);
        $this->assertSame('schedule', AdminUi::current('admin/schedule-enable')['section']);
        $this->assertSame('success', AdminUi::tone('published'));
        $this->assertStringContainsString('&lt;b&gt;', AdminUi::badge('x', '<b>'));
    }

    private function assertSafeAssets(string $body, string $path): void
    {
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/', $body, $path);
        $this->assertDoesNotMatchRegularExpression('/\sstyle=|<style|\son[a-z]+=/i', $body, $path);
        preg_match_all('/(?:src|href)="([^"]*\/assets\/[^"?]+)/', $body, $m);
        $this->assertNotEmpty($m[1], $path);
        foreach (array_unique($m[1]) as $asset) {
            $this->assertStringStartsWith(self::BASE . '/assets/', $asset, $path);
            $this->assertFileExists(dirname(__DIR__, 2) . '/public' . substr($asset, strlen(self::BASE)), $path);
        }
    }

    private function page(string $path, ?array $cookies = null): string
    {
        $response = $this->app->handle(new Request('GET', $path, [], [], ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => 'GET'], $cookies ?? $this->cookies));
        $this->assertSame(200, $response->status, $path);
        return $response->body;
    }
}
