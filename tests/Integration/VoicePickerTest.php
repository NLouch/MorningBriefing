<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\App;
use MorningBrief\Http\Request;
use MorningBrief\Http\Response;
use PDO;
use PHPUnit\Framework\TestCase;

final class VoicePickerTest extends TestCase
{
    private const CSRF = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';
    private const KEY = 'sk_dummy_eleven_picker';

    private App $app;
    private PDO $pdo;
    private string $mockDir;
    /** @var resource|null */
    private $server;
    private int $port = 0;

    protected function setUp(): void
    {
        $this->mockDir = sys_get_temp_dir() . '/fake-elevenlabs';
        @mkdir($this->mockDir);
        foreach (['missing-voices-read', 'voice-list.log', 'fail-at', 'count'] as $file) {
            $path = $this->mockDir . '/' . $file;
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->startServer();
        $this->app = $this->boot();
        $this->pdo = $this->app->db->pdo();
        $this->reset();
        $this->app->setup->saveCredential('elevenlabs', self::KEY);
        $this->app->voiceCatalog->clear();
    }

    protected function tearDown(): void
    {
        $this->reset();
        $this->app->voiceCatalog->clear();
        $this->app->db->close();
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    private function reset(): void
    {
        foreach (['credentials', 'price_catalog', 'cost_ledger', 'provider_requests', 'voices'] as $table) {
            $this->pdo->exec("DELETE FROM {$table}");
        }
        $this->pdo->exec("DELETE FROM settings WHERE `key` = 'presenters'");
    }

    private function startServer(): void
    {
        $this->port = 18000 + random_int(0, 1000);
        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, dirname(__DIR__) . '/fixtures/fake-elevenlabs-server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $ok = false;
        for ($i = 0; $i < 40; $i++) {
            $fp = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);
            if (is_resource($fp)) {
                fclose($fp);
                $ok = true;
                break;
            }
            usleep(50_000);
        }
        $this->assertTrue($ok, 'The mock ElevenLabs server did not start.');
    }

    private function boot(): App
    {
        $config = array_replace_recursive(mb_boot()->config, [
            'providers' => ['elevenlabs' => ['mock_url' => 'http://127.0.0.1:' . $this->port . '/v1']],
        ]);
        $app = new App($config);
        if (!$app->auth->ownerExists()) {
            $app->auth->createOwner('nik', 'correct-horse-battery');
        }
        return $app;
    }

    private function call(string $method, string $path, array $post = [], array $query = []): Response
    {
        if ($method === 'POST') {
            $post['_csrf'] ??= hash_hmac('sha256', self::CSRF, (string) $this->app->config['key']);
        }
        return $this->app->handle(new Request($method, $path, $query, $post, ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => $method], ['mb_session' => $this->app->auth->issueSession(1), 'mb_csrf' => self::CSRF]));
    }

    private function page(): string
    {
        $response = $this->call('GET', '/admin/setup', [], ['step' => 'voices']);
        $this->assertSame(200, $response->status);
        return $response->body;
    }

    /** @return list<string> */
    private function listCalls(): array
    {
        $log = $this->mockDir . '/voice-list.log';
        if (!is_file($log)) {
            return [];
        }
        return array_values(array_filter(explode("\n", (string) file_get_contents($log))));
    }

    public function testVoiceListLoadsFromPaginatedElevenLabsPages(): void
    {
        $body = $this->page();
        $this->assertStringContainsString('Ann Preview', $body);
        $this->assertStringContainsString('Ben Preview', $body);
        $this->assertStringContainsString('premade', $body);
        $this->assertStringContainsString('British', $body);
        $this->assertStringContainsString('cloned', $body);
        $this->assertStringContainsString('Refresh voices', $body);
        $this->assertStringNotContainsString(self::KEY, $body);
        $this->assertStringNotContainsString('xi-api-key', $body);
        $calls = $this->listCalls();
        $this->assertCount(2, $calls);
        $this->assertStringContainsString('GET /v2/voices?page_size=100&include_total_count=false', $calls[0]);
        $this->assertStringContainsString('next_page_token=page-2', $calls[1]);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM cost_ledger')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM provider_requests')->fetchColumn());

        $again = $this->page();
        $this->assertStringContainsString('from a recent list', $again);
        $this->assertCount(2, $this->listCalls());

        $this->assertSame(303, $this->call('POST', '/admin/setup', ['action' => 'refresh_voices', 'step' => 'voices'])->status);
        $this->assertCount(4, $this->listCalls());
        $audit = (string) json_encode($this->pdo->query("SELECT event, redacted_details_json FROM audit_events WHERE event = 'setup.voices.refresh'")->fetchAll());
        $this->assertStringContainsString('setup.voices.refresh', $audit);
        $this->assertStringNotContainsString(self::KEY, $audit);
    }

    public function testSelectionSavesTheVoiceIdAndDisplayName(): void
    {
        $this->page();
        $save = $this->call('POST', '/admin/setup', [
            'action' => 'save_voices',
            'step' => 'voices',
            'voice_id_A' => 'vaPreviewVoice01',
            'voice_name_A' => 'Studio Ann',
            'authorised_A' => '1',
            'voice_id_B' => 'vbPreviewVoice02',
            'voice_name_B' => '',
            'authorised_B' => '1',
        ]);
        $this->assertSame(303, $save->status);
        $saved = $this->app->setup->voices();
        $this->assertSame('vaPreviewVoice01', $saved['A']['external_voice_id']);
        $this->assertSame('Studio Ann', $saved['A']['name']);
        $this->assertSame('vbPreviewVoice02', $saved['B']['external_voice_id']);
        $this->assertSame('Ben Preview', $saved['B']['name']);
        $page = $this->page();
        $this->assertStringContainsString('I am authorised to use this voice', $page);
        $this->assertStringContainsString('Check status', $page);
        $this->assertStringContainsString('Studio Ann', $page);
    }

    public function testPermissionFailureFallsBackToManualEntry(): void
    {
        file_put_contents($this->mockDir . '/missing-voices-read', '1');
        $this->app->voiceCatalog->clear();
        $body = $this->page();
        $this->assertStringContainsString('missing the voices_read permission', $body);
        $this->assertStringContainsString('paste a voice ID', $body);
        $this->assertStringContainsString('name="voice_id_A"', $body);
        $this->assertStringNotContainsString('name="voice_id_manual_A"', $body);
        $this->assertStringNotContainsString(self::KEY, $body);

        $save = $this->call('POST', '/admin/setup', [
            'action' => 'save_voices',
            'step' => 'voices',
            'voice_id_A' => 'manualVoiceA1',
            'voice_name_A' => 'Manual Ann',
            'authorised_A' => '1',
            'voice_id_B' => 'manualVoiceB1',
            'voice_name_B' => 'Manual Ben',
            'authorised_B' => '1',
        ]);
        $this->assertSame(303, $save->status);
        $this->assertSame('manualVoiceA1', $this->app->setup->voices()['A']['external_voice_id']);
    }

    public function testMissingSavedVoiceIsShownOnThePicker(): void
    {
        $this->call('POST', '/admin/setup', [
            'action' => 'save_voices',
            'step' => 'voices',
            'voice_id_A' => 'goneVoiceId01',
            'voice_name_A' => 'Old Ann',
            'authorised_A' => '1',
            'voice_id_B' => 'vbPreviewVoice02',
            'voice_name_B' => 'Ben Preview',
            'authorised_B' => '1',
        ]);
        $body = $this->page();
        $this->assertStringContainsString('no longer in this ElevenLabs account', $body);
        $this->assertStringContainsString('goneVoiceId01', $body);
        $this->assertStringContainsString('Saved voice, not in this account', $body);
        $this->assertStringContainsString('Ben Preview', $body);
        $this->assertStringNotContainsString(self::KEY, $body);
    }
}
