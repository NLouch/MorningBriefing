<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\App;
use MorningBrief\Infrastructure\Adapters\SmtpMailer;
use MorningBrief\Domain\Security\SsrfGuard;
use MorningBrief\Http\Request;
use MorningBrief\Http\Response;
use MorningBrief\Infrastructure\Adapters\CloudConvertMastering;
use MorningBrief\Infrastructure\Adapters\ElevenLabsSpeech;
use MorningBrief\Infrastructure\Adapters\MetOfficeForecast;
use MorningBrief\Infrastructure\Adapters\OpenAiResponses;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Http\ProviderHttp;
use MorningBrief\Infrastructure\Http\SafeHttpClient;
use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/fixtures/fake-openai.php';
require_once dirname(__DIR__) . '/fixtures/fake-elevenlabs.php';
require_once dirname(__DIR__) . '/fixtures/fake-metoffice.php';

final class AutomaticRunsTest extends TestCase
{
    private const CSRF = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const KEY = 'dummy-eleven-value-789';

    private App $app;
    private PDO $pdo;
    private int $firstRun = 0;
    private array $enabledTopics = [];
    private string $feed = '';
    private array $run = [];
    private array $saved = [];
    private array $jobs = [];
    private array $images = [];
    private ?array $imageFailure = null;
    private float $lufs = -19.2;
    private int $weatherCalls = 0;
    private int $weatherStatus = 200;
    private Clock $clock;
    private array $mail = [];
    private string $mailResult = 'ok';
    private array $prompts = [];
    private int $speechCalls = 0;
    private ?array $cloudFailure = null;
    private array $enabledSources = [];

    protected function setUp(): void
    {
        $now = new \DateTimeImmutable('2026-12-02 02:00:00', new \DateTimeZone('UTC'));
        $http = new SafeHttpClient(new SsrfGuard(static fn (): array => ['93.184.216.34']), 5, 500_000, fn (): array => ['status' => 200, 'headers' => [], 'body' => $this->feed]);
        $openai = new OpenAiResponses(function (string $m, string $p, ?array $payload): array {
            if ($p === '/images/generations') {
                $this->assertReserved();
                $this->images[] = $payload;
                return $this->imageFailure ?? [200, fake_openai_image()];
            }
            $this->assertReserved();
            $this->prompts[] = (string) $payload['input'][1]['content'];
            return [200, fake_openai_completed('resp_' . count($this->prompts), fake_openai_output($payload))];
        });
        $speech = new ElevenLabsSpeech(function (array $request): array {
            $this->assertReserved();
            $this->speechCalls++;
            $input = $request['body']['inputs'][0];
            return ['status' => 200, 'headers' => ['content-type' => 'audio/mpeg', 'character-cost' => (string) mb_strlen($input['text']), 'request-id' => 'r'], 'body' => fake_elevenlabs_audio($input['voice_id'], $input['text'])];
        });
        $cloud = new CloudConvertMastering(new ProviderHttp($this->cloud(...)));
        $forecast = new MetOfficeForecast(new ProviderHttp(function (string $m, string $url, array $headers) use ($now): array {
            $this->weatherCalls++;
            $this->assertSame('dummy-metoffice-value', $headers['apikey']);
            $this->assertStringStartsWith(MetOfficeForecast::BASE_URL . '/point/hourly?latitude=51.5', $url);
            return ['status' => $this->weatherStatus, 'body' => fake_metoffice_hourly($now)];
        }));
        $mailer = new SmtpMailer(transport: function (array $o, string $subject, string $body): string {
            $this->mail[] = ['to' => $o['to'], 'subject' => $subject, 'body' => $body];
            if ($this->mailResult === 'throw') {
                throw new \RuntimeException('down');
            }
            return $this->mailResult;
        });
        $this->clock = new Clock($now);
        $this->app = new App(mb_boot()->config, $http, $this->clock, null, $openai, $speech, $cloud, $forecast, $mailer);
        if (!$this->app->auth->ownerExists()) {
            $this->app->auth->createOwner('nik', 'correct-horse-battery');
        }
        $this->pdo = $this->app->db->pdo();
        foreach (['weather', 'format', 'programme', 'schedule'] as $key) {
            $this->saved[$key] = $this->app->settings->get($key);
        }
        $this->resetSetup();
        $this->pdo->exec("UPDATE runs SET state = 'cancelled' WHERE state IN ('queued', 'running', 'waiting_retry')");
        $this->firstRun = (int) $this->pdo->query('SELECT COALESCE(MAX(id), 0) FROM runs')->fetchColumn();
        $this->enabledTopics = $this->pdo->query('SELECT id FROM topics WHERE enabled = 1')->fetchAll(PDO::FETCH_COLUMN);
        $this->pdo->exec('UPDATE topics SET enabled = 0');

        $setup = $this->app->setup;
        $setup->saveCredential('openai', 'dummy-openai-value-456');
        $setup->saveCredential('elevenlabs', self::KEY);
        $setup->saveCredential('cloudconvert', str_repeat('c', 1200));
        $setup->saveCredential('smtp', 'dummy-smtp-value');
        $setup->saveModels(['research' => 'gpt-6.2-sol', 'script' => 'gpt-6.2-sol', 'tts' => 'eleven_v4', 'image' => 'gpt-image-2.6-flare', 'smtp_host' => 'smtp.example.com', 'smtp_port' => '465', 'smtp_username' => 'news@example.com', 'smtp_from' => 'news@example.com', 'smtp_to' => 'owner@example.com']);
        $setup->savePrice('research', '4', '1000000', '60000', '');
        $setup->savePrice('script', '5', '1000000', '30000', '');
        $setup->savePrice('tts', '0.07', '1000', '15000', '');
        $setup->savePrice('cloudconvert', '13', '1000', '3', '');
        $setup->savePrice('image', '0.05', '1', '1', '');
        $setup->saveVoices(['voice_id_A' => 'voiceA', 'voice_name_A' => 'Alice', 'authorised_A' => '1', 'voice_id_B' => 'voiceB', 'voice_name_B' => 'Ben', 'authorised_B' => '1'], 1);
        $setup->saveBudgets('20', '2', '80');
        $this->pdo->exec('DELETE FROM scheduled_runs');
        $this->pdo->exec('DELETE FROM automatic_runs');
        $this->pdo->exec('DELETE FROM schedule_blackouts');
        $this->pdo->exec('DELETE FROM notification_events');
        $this->pdo->exec("DELETE FROM cron_state WHERE `key` <> 'migrated'");
        $this->enabledSources = $this->pdo->query('SELECT id FROM sources WHERE enabled = 1')->fetchAll(PDO::FETCH_COLUMN);
        $this->pdo->exec('UPDATE sources SET enabled = 0');
        $topic = (int) $this->pdo->query("SELECT id FROM topics WHERE slug = 'smart-home'")->fetchColumn();
        $this->pdo->exec("UPDATE topics SET enabled = 1 WHERE id = {$topic}");
        $this->call('POST', '/admin/sources', ['url' => 'https://news.draft.example/rss', 'publisher' => 'Draft Paper', 'enabled' => '1', 'topics' => [(string) $topic]]);
        $this->feedOf([
            ['a', 'Harbour bridge reopens after repairs', 'Officials said 40 people took part in the opening ceremony.', '2026-12-02 01:00'],
            ['b', 'Council approves new library opening hours', 'Residents welcomed the longer evening access.', '2026-12-02 01:10'],
        ]);
    }

    private function assertReserved(): void
    {
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM provider_requests WHERE status = 'reserved'")->fetchColumn(), 'Budget is reserved before the call.');
    }

    private function cloud(string $method, string $url, array $headers, mixed $body): array
    {
        if (str_starts_with($url, 'https://upload.cloudconvert.com/')) {
            $id = basename($url);
            $this->assertSame('mix.mp3', $body['file']->getPostFilename());
            $this->jobs[$id]['audio'] = (string) file_get_contents($body['file']->getFilename());
            return ['status' => 201, 'body' => ''];
        }
        if (str_starts_with($url, 'https://storage.cloudconvert.com/')) {
            return ['status' => 200, 'body' => $this->jobs[basename($url)]['audio']];
        }
        $this->assertSame('Bearer ' . str_repeat('c', 1200), $headers['Authorization']);
        if ($method === 'POST') {
            $this->assertReserved();
            if ($this->cloudFailure !== null) {
                return $this->cloudFailure;
            }
            $id = 'job' . (count($this->jobs) + 1);
            $this->jobs[$id] = ['payload' => json_decode((string) $body, true)];
            return ['status' => 201, 'body' => ['data' => ['id' => $id, 'status' => 'waiting', 'tasks' => [['name' => 'source', 'result' => ['form' => ['url' => 'https://upload.cloudconvert.com/' . $id, 'parameters' => ['key' => $id]]]]]]]];
        }
        $id = basename($url);
        if ($method === 'DELETE') {
            $this->jobs[$id]['deleted'] = true;
            return ['status' => 204, 'body' => ''];
        }
        $measure = '{"input_i":"-24.1","input_tp":"-6.0","input_lra":"4.2","input_thresh":"-34.5","target_offset":"0.3"}';
        $verify = "Summary:\n Integrated loudness:\n I: {$this->lufs} LUFS\n True peak:\n Peak: -2.4 dBFS";
        $tasks = [];
        foreach ($this->jobs[$id]['payload']['tasks'] as $name => $task) {
            $tasks[] = ['name' => $name, 'credits' => $task['operation'] === 'command' ? 1 : 0, 'result' => match ($name) {
                'measure' => ['output' => $measure],
                'verify' => ['output' => $verify],
                'export' => ['files' => [['url' => 'https://storage.cloudconvert.com/' . $id]]],
                default => [],
            }];
        }
        return ['status' => 200, 'body' => ['data' => ['id' => $id, 'status' => 'finished', 'tasks' => $tasks]]];
    }

    protected function tearDown(): void
    {
        $pdo = $this->pdo;
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $runIds = implode(',', $pdo->query('SELECT id FROM runs WHERE id > ' . $this->firstRun)->fetchAll(PDO::FETCH_COLUMN) ?: [0]);
        $this->resetSetup();
        foreach (['automatic_runs', 'scheduled_runs', 'schedule_blackouts', 'notification_events', 'cron_state'] as $table) {
            $pdo->exec("DELETE FROM {$table}");
        }
        $pdo->exec("DELETE FROM settings WHERE `key` IN ('automation', 'notifications')");
        $pdo->exec("UPDATE schedules SET start_local = '04:30', cutoff_local = '04:30', target_local = '07:00', late_policy = 'publish_late_labelled'");
        $eps = implode(',', $pdo->query("SELECT episode_id FROM live_finishes WHERE run_id IN ({$runIds}) AND episode_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) ?: [0]);
        foreach (['chapters', 'episode_stories', 'playback_progress', 'feedback'] as $table) {
            $pdo->exec("DELETE FROM {$table} WHERE episode_id IN ({$eps})");
        }
        $pdo->exec("DELETE FROM episodes WHERE id IN ({$eps})");
        $pdo->exec("DELETE FROM live_finishes WHERE run_id IN ({$runIds})");
        $pdo->exec("DELETE FROM validation_checks WHERE run_id IN ({$runIds})");
        $pdo->exec("DELETE FROM artifacts WHERE kind LIKE 'episode\\_%' OR kind = 'brand_logo'");
        foreach ($this->saved as $key => $value) {
            $this->app->settings->put($key, $value, null);
        }
        $storyIds = implode(',', $pdo->query("SELECT story_id FROM story_updates WHERE run_id IN ({$runIds})")->fetchAll(PDO::FETCH_COLUMN) ?: [0]);
        $pdo->exec("DELETE c FROM live_audio_clips c JOIN live_audio a ON a.id = c.audio_id WHERE a.run_id IN ({$runIds})");
        $pdo->exec("DELETE FROM live_audio WHERE run_id IN ({$runIds})");
        $pdo->exec("DELETE FROM artifacts WHERE kind IN ('live_clip', 'live_review_mix')");
        $pdo->exec("DELETE c FROM live_draft_calls c JOIN live_drafts d ON d.id = c.draft_id WHERE d.run_id IN ({$runIds})");
        $pdo->exec("DELETE cs FROM claim_sources cs JOIN claims c ON c.id = cs.claim_id WHERE c.run_id IN ({$runIds})");
        $pdo->exec("DELETE s FROM segments s JOIN scripts sc ON sc.id = s.script_id WHERE sc.run_id IN ({$runIds})");
        foreach (['live_drafts', 'claims', 'research_packets', 'scripts', 'stage_runs', 'ingest_events', 'ingest_rejections', 'selections', 'story_updates'] as $table) {
            $pdo->exec("DELETE FROM {$table} WHERE run_id IN ({$runIds})");
        }
        $pdo->exec("DELETE FROM story_articles WHERE article_id IN (SELECT id FROM (SELECT id FROM articles WHERE canonical_url LIKE 'https://draft.example/%') a)");
        $pdo->exec("DELETE st FROM story_topics st JOIN stories s ON s.id = st.story_id WHERE s.id IN ({$storyIds}) AND NOT EXISTS (SELECT 1 FROM story_articles sa WHERE sa.story_id = s.id)");
        $pdo->exec("DELETE s FROM stories s WHERE s.id IN ({$storyIds}) AND NOT EXISTS (SELECT 1 FROM story_updates u WHERE u.story_id = s.id)");
        $pdo->exec("DELETE FROM articles WHERE canonical_url LIKE 'https://draft.example/%'");
        $pdo->exec("DELETE t FROM source_topics t JOIN sources s ON s.id = t.source_id WHERE s.host LIKE '%.draft.example'");
        $pdo->exec("DELETE FROM sources WHERE host LIKE '%.draft.example'");
        $pdo->exec("DELETE e FROM editions e JOIN runs r ON r.edition_id = e.id WHERE r.id IN ({$runIds})");
        $pdo->exec("DELETE FROM runs WHERE id IN ({$runIds})");
        if ($this->enabledSources !== []) {
            $pdo->exec('UPDATE sources SET enabled = 1 WHERE id IN (' . implode(',', array_map('intval', $this->enabledSources)) . ')');
        }
        $this->app->schedules->migrate();
        $pdo->exec('UPDATE topics SET enabled = 0');
        if ($this->enabledTopics !== []) {
            $pdo->exec('UPDATE topics SET enabled = 1 WHERE id IN (' . implode(',', array_map('intval', $this->enabledTopics)) . ')');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        mb_close_db($this->app->db);
    }

    private function resetSetup(): void
    {
        foreach (['credentials', 'price_catalog', 'cost_ledger', 'provider_requests', 'voices'] as $table) {
            $this->pdo->exec("DELETE FROM {$table}");
        }
        $this->pdo->exec("UPDATE provider_profiles SET model = '', options_json = NULL, capability_json = NULL, validated_at = NULL");
        $this->pdo->exec("DELETE FROM settings WHERE `key` = 'presenters'");
        $this->pdo->exec('UPDATE budgets SET limit_micros = NULL, warning_pct = 80');
    }

    private function call(string $method, string $path, array $post = [], array $server = [], array $query = [], array $files = []): Response
    {
        if ($method === 'POST') {
            $post['_csrf'] ??= hash_hmac('sha256', self::CSRF, (string) $this->app->config['key']);
        }
        return $this->app->handle(new Request($method, $path, $query, $post, $server + ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => $method], ['mb_session' => $this->app->auth->issueSession(1), 'mb_csrf' => self::CSRF], [], '', $files));
    }

    private function feedOf(array $items): void
    {
        $this->feed = '<?xml version="1.0"?><rss version="2.0"><channel><title>D</title>';
        foreach ($items as [$id, $title, $text, $at]) {
            $date = (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->format(DATE_RSS);
            $this->feed .= "<item><title>{$title}</title><link>https://draft.example/{$id}</link><description>{$text}</description><pubDate>{$date}</pubDate></item>";
        }
        $this->feed .= '</channel></rss>';
    }

    private function at(string $time): void
    {
        $this->clock->set(new \DateTimeImmutable($time, new \DateTimeZone('UTC')));
    }

    private function schedule(array $over = []): int
    {
        $fields = $over + ['action' => 'save', 'name' => 'Midweek', 'repeat_kind' => 'weekly', 'weekdays' => ['wed', 'fri'], 'hours_back' => '48', 'start_local' => '04:30', 'cutoff_local' => '04:30', 'ready_local' => '07:00', 'episode_minutes' => ''];
        $r = $this->call('POST', '/admin/schedule', $fields);
        $this->assertSame(303, $r->status, $r->body);
        return (int) $this->pdo->query('SELECT MAX(id) FROM scheduled_runs')->fetchColumn();
    }

    private function enable(string $publish = 'auto'): void
    {
        $this->assertSame(303, $this->call('POST', '/admin/schedule', ['action' => 'options', 'publish' => $publish, 'art' => 'generate'])->status);
        $body = $this->call('GET', '/admin/schedule/enable')->body;
        $this->assertSame(1, preg_match('/name="plan" value="([0-9a-f]+)"/', $body, $m), $body);
        $this->assertSame(303, $this->call('POST', '/admin/schedule/enable', ['plan' => $m[1], 'confirm' => '1'])->status);
    }

    private function tick(): array
    {
        $r = $this->app->automation->tick(60, false);
        $this->assertSame('ok', $r['status'], (string) json_encode($r));
        return $r;
    }

    private function last(): array
    {
        return $this->app->automation->recent(1)[0];
    }

    public function testSchedulesCanBeManaged(): void
    {
        $this->pdo->exec('DELETE FROM cron_state');
        $this->app->schedules->migrate();
        $this->app->schedules->migrate();
        $all = $this->app->schedules->all();
        $this->assertCount(1, $all);
        $this->assertSame(['04:30', '07:00', 24], [$all[0]['start_local'], $all[0]['ready_local'], (int) $all[0]['hours_back']]);
        $this->assertSame(303, $this->call('POST', '/admin/schedule', ['action' => 'delete', 'id' => (string) $all[0]['id'], 'confirm' => '1'])->status);
        $this->app->schedules->migrate();
        $this->assertSame([], $this->app->schedules->all());

        $id = $this->schedule(['episode_minutes' => '10']);
        $this->schedule(['name' => 'Monday', 'weekdays' => ['mon'], 'hours_back' => '72']);
        $clash = $this->call('POST', '/admin/schedule', ['action' => 'save', 'name' => 'Clash', 'repeat_kind' => 'weekly', 'weekdays' => ['fri'], 'hours_back' => '24', 'start_local' => '05:00', 'cutoff_local' => '05:00', 'ready_local' => '08:00']);
        $this->assertSame(422, $clash->status);
        $this->assertStringContainsString('overlaps', $clash->body);
        $this->schedule(['id' => (string) $id, 'name' => 'Wednesday and Friday']);
        $this->assertSame('Wednesday and Friday', $this->app->schedules->find($id)['name']);
        $once = $this->schedule(['name' => 'Special', 'repeat_kind' => 'once', 'one_off_date' => '2026-12-03']);
        $this->assertSame(303, $this->call('POST', '/admin/schedule', ['action' => 'toggle', 'id' => (string) $once, 'on' => '0'])->status);
        $this->assertSame(0, (int) $this->app->schedules->find($once)['enabled']);
        $this->assertSame(303, $this->call('POST', '/admin/schedule', ['action' => 'blackout', 'from' => '2026-12-04', 'note' => 'Away'])->status);
        $next = $this->app->schedules->upcoming(3);
        $this->assertSame(['2026-12-02', '2026-12-04', '2026-12-07'], array_column($next, 'date'));
        $this->assertTrue($next[1]['blackout']);
        $page = $this->call('GET', '/admin/schedule')->body;
        $this->assertStringContainsString('Every Wednesday and Friday', $page);
        $this->assertStringContainsString('/opt/alt/php83/usr/bin/php ', $page);
        $this->assertSame(419, $this->call('POST', '/admin/schedule', ['_csrf' => 'x', 'action' => 'disable'])->status);
    }

    public function testOffByDefaultAndNeedsConfirmation(): void
    {
        $this->schedule();
        $this->at('2026-12-02 04:31');
        $this->assertSame(0, $this->tick()['started']);
        $this->assertSame([], $this->app->automation->recent());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE canonical_url LIKE 'https://draft.example/%'")->fetchColumn());
        $this->assertStringContainsString('Last cron tick', $this->call('GET', '/admin')->body);
        $this->assertStringContainsString('Last cron tick', $this->call('GET', '/admin/health')->body);

        $body = $this->call('GET', '/admin/schedule/enable')->body;
        $this->assertStringContainsString('£2.00 per run', $body);
        $this->assertStringContainsString('£20.00 per month', $body);
        $token = $this->app->automation->readiness()['token'];
        $this->assertStringContainsString('Tick the box', $this->call('POST', '/admin/schedule/enable', ['plan' => $token])->body);
        $this->app->setup->saveBudgets('30', '2', '80');
        $this->assertStringContainsString('changed', $this->call('POST', '/admin/schedule/enable', ['plan' => $token, 'confirm' => '1'])->body);
        $this->assertFalse($this->app->automation->enabled());
        $this->enable();
        $this->assertSame(0, $this->tick()['started'], 'A slot that began before switching on is not started.');
        $this->app->setup->saveBudgets('40', '2', '80');
        $this->assertTrue($this->app->automation->limitsRaised());
    }

    public function testAutomaticRunPublishesOnceAndRemembersStories(): void
    {
        $this->app->setup->saveCredential('metoffice', 'dummy-metoffice-value');
        $this->assertSame(303, $this->call('POST', '/admin/weather', ['enabled' => '1', 'place' => 'London', 'latitude' => '51.5', 'longitude' => '-0.12'])->status);
        $this->schedule(['episode_minutes' => '10']);
        $this->enable();
        $first = $this->tick();
        $this->assertSame(2, $first['collected']['saved']);
        $this->assertSame([], $this->prompts);

        $this->at('2026-12-02 04:31');
        $this->assertSame(1, $this->tick()['started']);
        $a = $this->last();
        $this->assertSame('published', $a['state'], (string) $a['summary']);
        $runId = (int) $a['run_id'];
        $draft = $this->app->liveDraft->forRun($runId);
        $this->assertSame(10, $draft['plan']['target_minutes']);
        $this->assertSame('ok', $draft['plan']['weather']['result']['status']);
        $this->assertCount(2, $this->jobs);
        $this->assertCount(1, $this->images);
        $this->assertLessThanOrEqual(2_000_000, $this->app->gate->spend($runId)['committed']);
        $this->assertSame(0, $this->app->gate->spend($runId)['reserved']);
        $this->assertCount(1, $this->mail);
        $this->assertStringStartsWith('Episode ready: Midweek', $this->mail[0]['subject']);

        $calls = [count($this->prompts), $this->speechCalls];
        $this->at('2026-12-02 04:40');
        $this->assertSame(0, $this->tick()['started']);
        $this->app->notifications->queue('ready', $runId, $a['run_public_id'], 'Midweek', '2026-12-02', 'again');
        $this->tick();
        $this->assertSame($calls, [count($this->prompts), $this->speechCalls]);
        $this->assertCount(1, $this->mail);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM episodes WHERE status = 'published'")->fetchColumn());
        $page = $this->call('GET', '/admin/runs/' . $a['run_public_id'])->body;
        $this->assertStringContainsString('Scheduled run: Midweek', $page);

        $this->call('POST', '/admin/weather', ['place' => 'London', 'latitude' => '51.5', 'longitude' => '-0.12']);
        $this->feedOf([
            ['c', 'Harbour bridge closed again after storm damage', 'Engineers closed the harbour bridge on Thursday after storm damage to the deck.', '2026-12-03 20:00'],
            ['d', 'Council approves the new library opening hours', 'Residents welcomed the longer evening access.', '2026-12-03 21:00'],
        ]);
        $this->prompts = [];
        $this->at('2026-12-04 04:31');
        $this->tick();
        $b = $this->last();
        $this->assertSame('published', $b['state'], (string) $b['summary']);
        $cards = $this->app->selection->cardsForRun((int) $b['run_id']);
        $byClass = array_column($cards, null, 'classification');
        $this->assertSame(1, (int) $byClass['update']['included']);
        $this->assertSame(0, (int) $byClass['unchanged']['included']);
        $this->assertCount(2, $cards);
        $script = end($this->prompts);
        $this->assertStringContainsString('update_since', $script);
        $this->assertStringContainsString('"recap":true', $script);
        $this->assertStringContainsString('what has changed since', $script);
    }

    public function testHoldLateAndMailFailure(): void
    {
        $this->schedule();
        $this->enable('review');
        $this->mailResult = 'throw';
        $this->at('2026-12-02 04:31');
        $this->tick();
        $a = $this->last();
        $this->assertSame('held', $a['state'], (string) $a['summary']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM episodes WHERE status = 'published'")->fetchColumn());
        $this->assertSame('pending', $this->pdo->query("SELECT status FROM notification_events WHERE kind = 'held'")->fetchColumn());

        $this->call('POST', '/admin/schedule', ['action' => 'options', 'publish' => 'auto', 'art' => 'generate']);
        $this->feedOf([['e', 'Museum unveils pottery collection', 'Curators displayed Roman bowls from Kent.', '2026-12-04 02:00']]);
        $this->at('2026-12-04 07:30');
        $this->tick();
        $b = $this->last();
        $this->assertSame('published', $b['state'], (string) $b['summary']);
        $this->assertSame(1, (int) $b['late']);
        $package = $this->app->finish->forRun((int) $b['run_id'])['package'];
        $this->assertStringStartsWith('Late edition.', $package['summary']);
        $this->assertCount(1, $package['stories'], 'Stories held by another scheduled run are not repeated.');
    }

    public function testLateHoldBudgetAndFailure(): void
    {
        $this->schedule(['weekdays' => ['wed', 'thu', 'fri', 'sat']]);
        $this->call('POST', '/admin/schedule', ['action' => 'global', 'late_policy' => 'hold']);
        $this->enable();
        $this->at('2026-12-02 07:10');
        $this->tick();
        $this->assertSame('missed', $this->last()['state']);

        $this->cloudFailure = ['status' => 403, 'body' => ['code' => 'CREDITS_EXCEEDED', 'message' => 'You have exceeded your credits for ' . str_repeat('c', 1200)]];
        $this->feedOf([['f', 'Railway timetable changes announced', 'Commuters face longer journeys into Leeds.', '2026-12-03 02:00']]);
        $this->at('2026-12-03 04:31');
        $this->tick();
        $a = $this->last();
        $this->assertSame('failed', $a['state']);
        $this->assertStringContainsString('CREDITS_EXCEEDED: You have exceeded your credits', $a['summary']);
        $this->assertStringNotContainsString(str_repeat('c', 20), $a['summary']);
        $this->assertStringStartsWith('Run failed', end($this->mail)['subject']);

        $this->cloudFailure = null;
        $this->app->setup->saveBudgets('20', '0.01', '80');
        $this->feedOf([['g', 'Hospital appoints chief executive', 'The trust board named a new leader in Bristol.', '2026-12-04 02:00']]);
        $this->at('2026-12-04 04:31');
        $before = count($this->prompts);
        $this->tick();
        $this->assertSame('budget', $this->last()['state']);
        $this->assertSame($before, count($this->prompts));
        $this->assertStringStartsWith('Run stopped by budget', end($this->mail)['subject']);
    }

    public function testQuietPauseBlackoutAndCancel(): void
    {
        $this->schedule(['weekdays' => ['wed', 'thu', 'fri', 'sat'], 'hours_back' => '12', 'cutoff_local' => '05:00']);
        $this->enable();
        $this->at('2026-12-02 04:31');
        $this->assertSame(1, $this->tick()['started']);
        $a = $this->last();
        $this->assertSame('active', $a['state']);
        $this->app->worker->run(5);
        $this->assertSame('queued', $this->pdo->query('SELECT state FROM runs WHERE id = ' . (int) $a['run_id'])->fetchColumn(), 'Ingest waits for the cutoff.');
        $this->call('POST', '/admin/schedule', ['action' => 'global', 'paused' => '1', 'late_policy' => 'publish_late_labelled']);
        $this->at('2026-12-02 05:01');
        $this->tick();
        $this->assertSame('published', $this->last()['state'], 'Pausing leaves a run in progress alone.');

        $this->at('2026-12-03 04:31');
        $this->assertSame(0, $this->tick()['started']);
        $this->call('POST', '/admin/schedule', ['action' => 'global', 'late_policy' => 'publish_late_labelled']);
        $this->at('2026-12-04 04:31');
        $this->tick();
        $b = $this->last();
        $this->assertSame('active', $b['state']);
        $page = $this->call('GET', '/admin/runs/' . $b['run_public_id'])->body;
        $this->assertStringContainsString('Cancel run', $page);
        $r = $this->call('POST', '/admin/schedule', ['action' => 'cancel', 'id' => (string) $b['id'], 'confirm' => '1', 'back' => $b['run_public_id']]);
        $this->assertSame(303, $r->status);
        $this->at('2026-12-04 05:05');
        $this->tick();
        $this->assertSame('cancelled', $this->last()['state']);
        $this->assertSame('cancelled', $this->pdo->query('SELECT state FROM runs WHERE id = ' . (int) $b['run_id'])->fetchColumn());

        $this->at('2026-12-05 05:05');
        $this->tick();
        $this->assertSame('quiet', $this->last()['state'], (string) $this->last()['summary']);
        $this->assertCount(1, $this->mail);

        $this->call('POST', '/admin/schedule', ['action' => 'blackout', 'from' => '2026-12-09']);
        $this->at('2026-12-09 05:05');
        $this->assertSame(0, $this->tick()['started']);
    }

    public function testCancelDuringProductionStopsPaidCalls(): void
    {
        $this->schedule();
        $this->enable();
        $this->at('2026-12-02 04:31');
        $this->app->automation->tick(1, false);
        $a = $this->last();
        $runId = (int) $a['run_id'];
        $this->pdo->exec("UPDATE automatic_runs SET state = 'active', stage = 'audio' WHERE id = " . (int) $a['id']);
        $this->pdo->exec("UPDATE episodes SET status = 'unpublished'");
        $this->pdo->exec("UPDATE live_audio SET state = 'active' WHERE run_id = {$runId}");
        $this->app->automation->cancel((int) $a['id'], 1);
        $calls = $this->speechCalls;
        $run = $this->pdo->query('SELECT * FROM runs WHERE id = ' . $runId)->fetch();
        $this->app->liveAudio->advance($run, 'mix');
        $this->assertSame($calls, $this->speechCalls);
        $this->assertArrayHasKey('run_cancelled', $this->app->gate->previewLiveAudio($runId, 100)['reasons']);
        $this->assertSame('failed', $this->app->liveAudio->job($runId, 'mix')['state']);
    }

    public function testTestEmail(): void
    {
        $r = $this->call('POST', '/admin/notifications', ['action' => 'test']);
        $this->assertStringContainsString('accepted the email', $r->body);
        $this->assertSame('owner@example.com', $this->mail[0]['to']);
        $this->assertStringContainsString('Wait half a minute', $this->call('POST', '/admin/notifications', ['action' => 'test'])->body);
        $this->assertSame(303, $this->call('POST', '/admin/notifications', ['action' => 'save', 'failed' => '1'])->status);
        $this->assertSame(['ready' => false, 'held' => false, 'failed' => true, 'budget' => false], $this->app->notifications->enabled());
    }
}
