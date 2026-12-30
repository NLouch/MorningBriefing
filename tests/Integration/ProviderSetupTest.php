<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\App;
use MorningBrief\Application\ProviderProbe;
use MorningBrief\Application\SetupService;
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Security\SsrfGuard;
use MorningBrief\Domain\Setup\ElevenLabsError;
use MorningBrief\Http\Request;
use MorningBrief\Http\Response;
use MorningBrief\Infrastructure\Cipher;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\CredentialKey;
use MorningBrief\Infrastructure\CredentialStore;
use PDO;
use PHPUnit\Framework\TestCase;

final class ProviderSetupTest extends TestCase
{
    private const CSRF = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const DUMMY = 'dummy-provider-value-123';

    private App $app;
    private PDO $pdo;
    /** @var list<string> */
    private array $probes = [];
    private int $probeStatus = 200;

    protected function setUp(): void
    {
        $this->app = $this->boot();
        $this->pdo = $this->app->db->pdo();
        $this->reset();
    }

    protected function tearDown(): void
    {
        $this->reset();
        mb_close_db($this->app->db);
    }

    private function reset(): void
    {
        foreach (['credentials', 'price_catalog', 'cost_ledger', 'provider_requests', 'voices'] as $table) {
            $this->pdo->exec("DELETE FROM {$table}");
        }
        $this->pdo->exec("UPDATE provider_profiles SET model = '', options_json = NULL, capability_json = NULL, validated_at = NULL");
        $this->pdo->exec("DELETE FROM settings WHERE `key` = 'presenters'");
        $this->pdo->exec('UPDATE budgets SET limit_micros = NULL, warning_pct = 80');
    }

    private function boot(array $overrides = []): App
    {
        $config = array_replace_recursive(mb_boot()->config, $overrides);
        $app = new App($config, null, new Clock(new \DateTimeImmutable('2026-12-10 12:00:00', new \DateTimeZone('UTC'))), function (SetupService $setup): ProviderProbe {
            return new ProviderProbe($setup, new SsrfGuard(static fn (): array => ['93.184.216.34']), function (string $url): int {
                $this->probes[] = $url;
                return $this->probeStatus;
            }, static fn (): bool => true);
        });
        if (!$app->auth->ownerExists()) {
            $app->auth->createOwner('nik', 'correct-horse-battery');
        }
        return $app;
    }

    private function live(): App
    {
        return $this->boot(['mode' => 'production', 'adapter_mode' => 'live']);
    }

    private function call(string $method, string $path, array $post = [], array $query = [], ?App $app = null): Response
    {
        $app ??= $this->app;
        if ($method === 'POST') {
            $post['_csrf'] ??= hash_hmac('sha256', self::CSRF, (string) $app->config['key']);
        }
        return $app->handle(new Request($method, $path, $query, $post, ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => $method], ['mb_session' => $app->auth->issueSession(1), 'mb_csrf' => self::CSRF]));
    }

    private function post(string $action, array $fields = []): Response
    {
        return $this->call('POST', '/admin/setup', ['action' => $action, 'step' => 'overview'] + $fields);
    }

    private function page(string $step, ?App $app = null): string
    {
        $response = $this->call('GET', '/admin/setup', [], ['step' => $step], $app);
        $this->assertSame(200, $response->status);
        return $response->body;
    }

    private function standardRun(string $mode): int
    {
        $schedule = $this->app->settings->schedule();
        $created = $this->app->scheduler->enqueueManualReview((int) $schedule['id'], '2026-10-01', $schedule);
        $id = (int) $created['run_id'];
        $this->pdo->prepare("UPDATE runs SET feed_mode = ?, state = 'cancelled' WHERE id = ?")->execute([$mode, $id]);
        return $id;
    }

    private function configureResearch(App $app): void
    {
        $app->setup->saveCredential('openai', self::DUMMY);
        $app->setup->saveModels(['research' => 'my-custom-model']);
        // £10 per million tokens and 50,000 tokens is £0.50, or £0.60 with headroom.
        $app->setup->savePrice('research', '10', '1000000', '50000', 'test tariff');
        $app->setup->saveBudgets('10', '1', '80');
    }

    public function testCredentialIsEncryptedHiddenAndAudited(): void
    {
        $this->assertSame(419, $this->call('POST', '/admin/setup', ['_csrf' => 'wrong', 'action' => 'save_credential', 'name' => 'openai', 'credential' => self::DUMMY])->status);
        $this->assertSame(303, $this->post('save_credential', ['name' => 'openai', 'credential' => self::DUMMY])->status);
        $row = $this->pdo->query("SELECT ciphertext, nonce FROM credentials WHERE name = 'openai'")->fetch();
        $this->assertStringNotContainsString(self::DUMMY, (string) $row['ciphertext']);
        $this->assertSame(self::DUMMY, $this->app->setup->credential('openai'));

        $this->assertSame(303, $this->post('save_credential', ['name' => 'openai', 'credential' => self::DUMMY . '-2'])->status);
        $this->assertSame(self::DUMMY . '-2', $this->app->setup->credential('openai'));

        foreach (['overview', 'credentials', 'models', 'voices', 'budget', 'review'] as $step) {
            $this->assertStringNotContainsString(self::DUMMY, $this->page($step), $step);
        }
        foreach (['/admin', '/admin/providers', '/admin/voices', '/admin/budgets', '/admin/health', '/admin/audit'] as $path) {
            $response = $this->call('GET', $path);
            $this->assertSame(200, $response->status, $path);
            $this->assertStringNotContainsString(self::DUMMY, $response->body, $path);
        }
        $audit = $this->pdo->query("SELECT event, redacted_details_json FROM audit_events WHERE event LIKE 'setup.%'")->fetchAll();
        $this->assertContains('setup.credential.replace', array_column($audit, 'event'));
        $this->assertStringNotContainsString(self::DUMMY, json_encode($audit));

        $manifest = $this->app->backup->create();
        $plain = (string) $this->app->backup->decrypt((string) file_get_contents($this->app->store->resolve($manifest['file'])));
        $this->assertArrayNotHasKey('credentials', json_decode($plain, true)['tables']);

        $this->assertStringContainsString('Tick the box', $this->post('remove_credential', ['name' => 'openai'])->body);
        $this->assertSame(303, $this->post('remove_credential', ['name' => 'openai', 'confirm' => '1'])->status);
        $this->assertNull($this->app->setup->credential('openai'));
    }

    public function testStoreNeedsItsOwnKeyAndConfigKeysWin(): void
    {
        $none = $this->boot(['credentials' => ['encryption_key' => '', 'key_file' => sys_get_temp_dir() . '/mb-missing-' . bin2hex(random_bytes(6))]]);
        $this->assertFalse($none->setup->store()->available());
        $this->assertStringContainsString('Saving credentials here is off.', $this->page('credentials', $none));
        $same = $this->boot(['credentials' => ['encryption_key' => (string) $this->app->config['key'], 'key_file' => sys_get_temp_dir() . '/mb-missing-' . bin2hex(random_bytes(6))]]);
        $this->assertFalse($same->setup->store()->available());

        $store = $this->app->setup->store();
        $store->put('openai', self::DUMMY);
        $this->assertNull((new CredentialStore($this->app->db, str_repeat('z', 40)))->reveal('openai'));
        $this->pdo->exec("UPDATE credentials SET name = 'brave' WHERE name = 'openai'");
        $this->assertNull($store->reveal('brave'));

        $configured = $this->boot(['providers' => ['openai' => ['api_key' => 'from-config-value', 'research_model' => 'cfg-model']]]);
        $this->assertSame('config', $configured->setup->credentialStatus('openai')['source']);
        $this->assertSame('cfg-model', $configured->setup->model('research'));
        $body = $this->page('credentials', $configured);
        $this->assertStringContainsString('Set in the server configuration.', $body);
        $this->assertStringNotContainsString('from-config-value', $body);
        $this->expectException(\InvalidArgumentException::class);
        $configured->setup->saveCredential('openai', self::DUMMY);
    }

    public function testGeneratedKeyFileIsCreatedOnceAndReused(): void
    {
        $dir = sys_get_temp_dir() . '/mb-key-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $file = $dir . '/credentials.key';
        $overrides = ['credentials' => ['encryption_key' => '', 'key_file' => $file]];
        try {
            $before = $this->boot($overrides);
            $this->assertFalse($before->setup->store()->available());
            $this->assertFileDoesNotExist($file);

            $configured = array_replace_recursive($this->app->config, ['credentials' => ['key_file' => $file]]);
            $this->assertSame('configured', CredentialKey::ensure($this->app->db, $configured));
            $this->assertFileDoesNotExist($file);

            $this->assertSame('created', CredentialKey::ensure($this->app->db, $before->config));
            $value = trim((string) file_get_contents($file));
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $value);
            $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
            $this->assertNotSame($this->app->config['key'], $value);
            $this->assertSame('existing', CredentialKey::ensure($this->app->db, $before->config));
            $this->assertSame('configured', CredentialKey::ensure($this->app->db, $configured));
            $this->assertSame('config', CredentialKey::store($this->app->db, $configured)->source);
            $this->assertSame($value, trim((string) file_get_contents($file)));
            $this->assertStringNotContainsString($value, CredentialKey::describe('created'));
            $this->assertSame(['credentials.key'], array_values(array_diff(scandir($dir), ['.', '..'])));

            $first = $this->boot($overrides);
            $response = $this->call('POST', '/admin/setup', ['action' => 'save_credential', 'step' => 'credentials', 'name' => 'openai', 'credential' => self::DUMMY], [], $first);
            $this->assertSame(303, $response->status);
            $second = $this->boot($overrides);
            $this->assertSame(self::DUMMY, $second->setup->credential('openai'));
            $body = $this->page('credentials', $second);
            $this->assertStringContainsString('config/credentials.key', $body);
            $this->assertStringNotContainsString($value, $body);
            $this->assertStringNotContainsString('config/local.php', $body);

            $manifest = $second->backup->create();
            $plain = $second->backup->decrypt((string) file_get_contents($second->store->resolve($manifest['file'])));
            $this->assertNotNull($plain);
            $this->assertStringNotContainsString($value, $plain);
            $this->assertStringNotContainsString($value, (string) json_encode($this->pdo->query('SELECT redacted_details_json FROM audit_events')->fetchAll()));

            unlink($file);
            try {
                CredentialKey::ensure($this->app->db, $before->config);
                $this->fail('A missing key for saved credentials must fail.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('is missing', $e->getMessage());
            }
            $this->assertFileDoesNotExist($file);
            $this->assertStringContainsString('is missing', $this->page('credentials', $this->boot($overrides)));

            file_put_contents($file, 'broken');
            try {
                CredentialKey::ensure($this->app->db, $before->config);
                $this->fail('An invalid key file must fail.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('invalid', $e->getMessage());
            }
            $this->assertSame('broken', file_get_contents($file));
        } finally {
            foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            rmdir($dir);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function unusableKeys(): array
    {
        return [
            'too short' => ['short-value', 'it is too short'],
            'bracket placeholder' => ['<new 64-character random value>', 'it is a placeholder'],
            'paste placeholder' => ['paste a new 64-character random value', 'it is a placeholder'],
            'old page placeholder' => ['a new random value of 64 characters', 'it is a placeholder'],
            'legacy template' => ['GENERATE_A_SEPARATE_CREDENTIAL_KEY', 'it is a placeholder'],
            'app key' => ['@app', 'it matches the app key or the backup key'],
            'backup key' => ['@backup', 'it matches the app key or the backup key'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableKeys')]
    public function testUnusableConfiguredKeyFallsBackToTheKeyFile(string $value, string $reason): void
    {
        $dir = sys_get_temp_dir() . '/mb-key-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $file = $dir . '/credentials.key';
        $value = match ($value) {
            '@app' => (string) $this->app->config['key'],
            '@backup' => (string) $this->app->config['backup']['encryption_key'],
            default => $value,
        };
        $overrides = ['credentials' => ['encryption_key' => $value, 'key_file' => $file]];
        try {
            $before = $this->boot($overrides);
            $this->assertFalse($before->setup->store()->available());
            $this->assertStringContainsString($reason, (string) $before->setup->store()->problem());
            $this->assertFileDoesNotExist($file);

            $log = CredentialKey::report($this->app->db, $before->config);
            $this->assertSame(['info', 'info'], array_column($log, 'level'));
            $this->assertStringContainsString($reason, $log[0]['message']);
            $this->assertStringContainsString('Created', $log[1]['message']);
            $key = (string) file_get_contents($file);
            $this->assertStringNotContainsString($value, (string) json_encode($log));
            $this->assertStringNotContainsString(trim($key), (string) json_encode($log));

            $web = $this->boot($overrides);
            $this->assertSame('file', $web->setup->store()->source);
            $web->setup->saveCredential('openai', self::DUMMY);
            $this->assertStringContainsString('config/credentials.key', $this->page('credentials', $web));

            $this->assertSame('existing', CredentialKey::ensure($this->app->db, $web->config));
            $this->assertSame($key, file_get_contents($file));
            $again = $this->boot($overrides);
            $this->assertSame('file', $again->setup->store()->source);
            $this->assertSame(self::DUMMY, $again->setup->credential('openai'));

            unlink($file);
            $log = CredentialKey::report($this->app->db, $again->config);
            $this->assertSame(['warning'], array_column($log, 'level'));
            $this->assertStringContainsString('Credential storage is off', $log[0]['message']);
            $this->assertStringContainsString($reason, $log[0]['message']);
            $this->assertFileDoesNotExist($file);
            $this->assertFalse($this->boot($overrides)->setup->store()->available());
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testCredentialsSavedWithAUsablePlaceholderKeepWorking(): void
    {
        $dir = sys_get_temp_dir() . '/mb-key-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $file = $dir . '/credentials.key';
        $value = 'paste a new 64-character random value';
        $overrides = ['credentials' => ['encryption_key' => $value, 'key_file' => $file]];
        try {
            (new CredentialStore($this->app->db, $value))->put('openai', self::DUMMY);
            $web = $this->boot($overrides);
            $this->assertSame('config', $web->setup->store()->source);
            $this->assertSame(self::DUMMY, $web->setup->credential('openai'));
            $log = CredentialKey::report($this->app->db, $web->config);
            $this->assertSame(['warning'], array_column($log, 'level'));
            $this->assertStringContainsString('Still using the configured credential encryption key', $log[0]['message']);
            $this->assertFileDoesNotExist($file);

            $stale = str_repeat('a', 64) . "\n";
            file_put_contents($file, $stale);
            $this->assertSame('placeholder_in_use', CredentialKey::ensure($this->app->db, $web->config));
            $this->assertSame(self::DUMMY, $this->boot($overrides)->setup->credential('openai'));

            $this->reset();
            $this->assertSame('existing', CredentialKey::ensure($this->app->db, $web->config));
            $this->assertSame($stale, file_get_contents($file));
            $this->assertSame('file', $this->boot($overrides)->setup->store()->source);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testMissingCiphersAreReportedWithoutCreatingAKey(): void
    {
        $file = sys_get_temp_dir() . '/mb-missing-' . bin2hex(random_bytes(6));
        foreach (['', 'short-value', str_repeat('k', 40)] as $value) {
            $config = array_replace_recursive($this->app->config, ['credentials' => ['encryption_key' => $value, 'key_file' => $file]]);
            $none = new Cipher(false, false);
            $log = CredentialKey::report($this->app->db, $config, $none);
            $this->assertSame(['warning'], array_column($log, 'level'));
            $this->assertStringContainsString('neither the OpenSSL nor the sodium PHP extension', $log[0]['message']);
            $this->assertFalse(CredentialKey::store($this->app->db, $config, $none)->available());
            $this->assertFileDoesNotExist($file);
        }
        $setup = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/staging-setup.php');
        $this->assertStringContainsString('::warning::', $setup);
        $this->assertStringContainsString('Cipher())->describe()', $setup);
    }

    public function testCredentialsWorkWithOpenSslWhenSodiumIsMissing(): void
    {
        $dir = sys_get_temp_dir() . '/mb-key-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $file = $dir . '/credentials.key';
        $cipher = new Cipher(true, false);
        $this->assertTrue($cipher->openssl);
        $this->assertFalse($cipher->sodium);
        $this->assertSame('openssl present, sodium missing, encryption AES-256-GCM via OpenSSL', $cipher->describe());
        try {
            $config = array_replace_recursive($this->app->config, ['credentials' => ['encryption_key' => 'short-value', 'key_file' => $file]]);
            $this->assertSame('created', CredentialKey::ensure($this->app->db, $config, $cipher));
            $store = CredentialKey::store($this->app->db, $config, $cipher);
            $this->assertTrue($store->available());
            $store->put('openai', self::DUMMY);
            $row = $this->pdo->query('SELECT ciphertext, nonce, key_version FROM credentials')->fetch();
            $this->assertSame(CredentialStore::AES_VERSION, (int) $row['key_version']);
            $this->assertSame(12, strlen((string) $row['nonce']));
            $this->assertSame(strlen(self::DUMMY) + 16, strlen((string) $row['ciphertext']));
            $this->assertSame(self::DUMMY, $store->reveal('openai'));
            $this->assertSame(self::DUMMY, CredentialKey::store($this->app->db, $config)->reveal('openai'));

            $key = hash_hkdf('sha256', trim((string) file_get_contents($file)), 32, 'morning-brief-credentials-v2');
            $stored = (string) $row['ciphertext'];
            $this->assertSame(self::DUMMY, openssl_decrypt(substr($stored, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, (string) $row['nonce'], substr($stored, -16), 'openai'));

            $store->put('openai', self::DUMMY);
            $this->assertNotSame($row['nonce'], $this->pdo->query('SELECT nonce FROM credentials')->fetchColumn());
            $this->assertNull((new CredentialStore($this->app->db, str_repeat('z', 40), [], null, 'config', $cipher))->reveal('openai'));
            $this->pdo->exec("UPDATE credentials SET name = 'brave'");
            $this->assertNull($store->reveal('brave'));
            $this->pdo->exec("UPDATE credentials SET name = 'openai'");
            $this->pdo->exec('UPDATE credentials SET ciphertext = SUBSTRING(ciphertext, 1, LENGTH(ciphertext) - 1)');
            $this->assertNull($store->reveal('openai'));
            $this->pdo->exec("UPDATE credentials SET ciphertext = 'x'");
            $this->assertNull($store->reveal('openai'));
            $store->put('openai', self::DUMMY);
            $this->pdo->exec("UPDATE credentials SET nonce = 'short'");
            $this->assertNull($store->reveal('openai'));
            $store->put('openai', self::DUMMY);
            $this->pdo->exec('UPDATE credentials SET key_version = 9');
            $this->assertNull($store->reveal('openai'));
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testLegacySodiumCredentialsStayReadable(): void
    {
        $sodium = new Cipher(false, true);
        if (!$sodium->sodium) {
            $this->markTestSkipped('sodium is unavailable');
        }
        $secret = (string) $this->app->config['credentials']['encryption_key'];
        (new CredentialStore($this->app->db, $secret, [], null, 'config', $sodium))->put('openai', self::DUMMY);
        $this->assertSame(CredentialStore::SODIUM_VERSION, (int) $this->pdo->query('SELECT key_version FROM credentials')->fetchColumn());
        $store = $this->app->setup->store();
        $this->assertSame(self::DUMMY, $store->reveal('openai'));
        $without = new CredentialStore($this->app->db, $secret, [], null, 'config', new Cipher(true, false));
        $this->assertNull($without->reveal('openai'));
        $without->put('openai', self::DUMMY);
        $this->assertSame(CredentialStore::AES_VERSION, (int) $this->pdo->query('SELECT key_version FROM credentials')->fetchColumn());
        $this->assertSame(self::DUMMY, $store->reveal('openai'));
    }

    public function testHealthReportsThisPhpBuildAndItsEncryption(): void
    {
        $check = $this->app->health->check()['checks']['encryption'];
        $this->assertTrue($check['ok']);
        $this->assertStringContainsString(PHP_VERSION, $check['detail']);
        $this->assertStringContainsString('AES-256-GCM via OpenSSL', $check['detail']);
        $this->assertTrue(array_key_exists('ext-openssl', json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true)['require']));
        $this->assertArrayNotHasKey('ext-sodium', json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true)['require']);
    }

    public function testRealKeysAreNotPlaceholders(): void
    {
        foreach ([bin2hex(random_bytes(32)), base64_encode(random_bytes(32)), 'test-credential-key-not-for-production', 'local-credential-key-not-for-production', 'correct horse battery staple 2026'] as $value) {
            $this->assertFalse(CredentialKey::isPlaceholder($value));
        }
        foreach (['GENERATE_A_UNIQUE_32_BYTE_KEY', 'YOUR_CREDENTIAL_KEY', 'replace this with your key', 'CHANGE_ME', 'php -r \'echo bin2hex(random_bytes(32)), PHP_EOL;\''] as $value) {
            $this->assertTrue(CredentialKey::isPlaceholder($value), $value);
        }
    }

    public function testDeployKeepsTheGeneratedKeyFilePrivate(): void
    {
        $root = dirname(__DIR__, 2);
        $deploy = (string) file_get_contents($root . '/deploy/php-staging.sh');
        $this->assertStringContainsString("--exclude '" . CredentialKey::RELATIVE_PATH . "'", $deploy);
        $this->assertSame(1, substr_count($deploy, '--delete'));
        $this->assertStringContainsString(CredentialKey::RELATIVE_PATH, (string) file_get_contents($root . '/.gitignore'));
        $this->assertStringContainsString('CredentialKey::ensure', (string) file_get_contents($root . '/bin/staging-setup.php'));
    }

    public function testModelsAndVoicesAreConfigurable(): void
    {
        $this->assertSame(303, $this->post('save_models', ['research' => 'vendor/model-x:1', 'script' => 'writer-1', 'image' => 'img', 'tts' => 'voice-model', 'smtp_port' => '587'])->status);
        $this->assertSame('vendor/model-x:1', $this->app->setup->model('research'));
        $this->assertSame('writer-1', $this->app->setup->model('script'));
        $this->assertStringContainsString('model ID can use', $this->post('save_models', ['research' => 'bad id'])->body);

        $this->assertStringContainsString('authorised', $this->post('save_voices', ['voice_id_A' => 'va'])->body);
        $voices = ['voice_id_A' => 'va', 'voice_name_A' => 'Ann', 'authorised_A' => '1', 'voice_id_B' => 'vb', 'voice_name_B' => 'Ben', 'authorised_B' => '1'];
        $this->assertSame(303, $this->post('save_voices', $voices)->status);
        $this->assertSame(303, $this->post('save_voices', $voices)->status);
        $saved = $this->app->setup->voices();
        $this->assertSame(['va', 'vb'], [$saved['A']['external_voice_id'], $saved['B']['external_voice_id']]);
        $this->assertSame('voice-model', $saved['A']['model']);
        $this->assertStringContainsString('Ben', $this->call('GET', '/admin/voices')->body);
    }

    public function testGateRefusesUntilEverythingIsInPlace(): void
    {
        $live = $this->live();
        $run = $this->standardRun('standard');
        $decision = $live->gate->check('research', $run);
        $this->assertFalse($decision['allowed']);
        foreach (['credential_openai', 'model', 'price', 'monthly_budget', 'run_budget'] as $code) {
            $this->assertArrayHasKey($code, $decision['reasons']);
        }
        $this->configureResearch($live);
        $decision = $live->gate->check('research', $run);
        $this->assertTrue($decision['allowed'], implode(' ', $decision['reasons']));
        $this->assertSame(600_000, $decision['estimate_micros']);

        $this->assertArrayHasKey('fixture_mode', $this->app->gate->check('research', $run)['reasons']);
        $this->assertArrayHasKey('run_mode', $live->gate->check('research', $this->standardRun('live_feeds'))['reasons']);
        $this->assertArrayHasKey('run_mode', $live->gate->check('research', $this->standardRun('fixture'))['reasons']);
        $this->assertFalse($live->gate->check('research')['allowed']);
        $this->assertFalse($live->gate->check('smtp', $run)['allowed']);

        $live->setup->saveModels(['research' => 'another-model']);
        $this->assertArrayHasKey('price', $live->gate->check('research', $run)['reasons']);
        $live->setup->saveModels(['research' => 'my-custom-model']);
        $live->setup->saveBudgets('', '1', '80');
        $this->assertArrayHasKey('monthly_budget', $live->gate->check('research', $run)['reasons']);
    }

    public function testReservationsEnforceRunAndMonthlyLimits(): void
    {
        $live = $this->live();
        $this->configureResearch($live);
        $live->setup->saveBudgets('1.50', '1', '50');
        $first = $this->standardRun('standard');
        $second = $this->standardRun('standard');
        $third = $this->standardRun('standard');
        $reserved = $live->gate->reserve('research', $first, 'one');
        $this->assertTrue($reserved['allowed']);
        $this->assertTrue($reserved['warning']);
        $this->assertArrayHasKey('duplicate_request', $live->gate->reserve('research', $first, 'one')['reasons']);
        $this->assertArrayHasKey('run_exceeded', $live->gate->reserve('research', $first, 'two')['reasons']);
        $this->assertTrue($live->gate->reserve('research', $second, 'three')['allowed']);
        $this->assertArrayHasKey('monthly_exceeded', $live->gate->check('research', $third)['reasons']);
        $this->assertSame(1_200_000, $live->gate->spend()['reserved']);

        // Costs from before the month began in London do not count.
        $this->pdo->exec("UPDATE cost_ledger SET occurred_at = '2026-11-30 23:59:59'");
        $this->assertSame(0, $live->gate->spend()['reserved']);
    }

    public function testBudgetFormAndMoneyParsing(): void
    {
        $this->assertSame(12_500_000, Money::microsFromGbp('£12.5'));
        $this->assertNull(Money::microsFromGbp('-1'));
        $this->assertSame('0.000125', Money::exactGbp(125));
        $this->assertStringContainsString('cannot be higher', $this->post('save_budget', ['monthly' => '5', 'run' => '6', 'warning' => '80'])->body);
        $this->assertSame(303, $this->post('save_budget', ['monthly' => '20', 'run' => '1.25', 'warning' => '75'])->status);
        $this->assertSame(['limit' => 1_250_000, 'warning_pct' => 75], $this->app->setup->budgets()['run']);
        $this->assertStringContainsString('£20.00', $this->call('GET', '/admin/budgets')->body);
    }

    public function testConnectionTestsAreExplicitAndReadOnly(): void
    {
        $this->configureResearch($this->app);
        $this->page('review');
        $this->assertSame([], $this->probes);
        $this->assertSame(303, $this->post('test', ['role' => 'research'])->status);
        $this->assertSame(['https://api.openai.com/v1/models/my-custom-model'], $this->probes);
        $this->assertStringContainsString('the model is available', $this->page('review'));
        $this->probeStatus = 401;
        $this->post('test', ['role' => 'research']);
        $body = $this->page('review');
        $this->assertStringContainsString('rejected this credential', $body);
        $this->assertStringNotContainsString(self::DUMMY, $body);
        $this->assertStringContainsString('No test is available', $this->post('test', ['role' => 'search'])->body);
        $this->assertCount(2, $this->probes);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM cost_ledger')->fetchColumn());
    }

    /** @param array<string, array{int, string}|int> $routes */
    private function elevenProbe(array $routes, array &$calls): ProviderProbe
    {
        $this->app->setup->saveCredential('elevenlabs', 'sk_dummy_eleven_key');
        return new ProviderProbe($this->app->setup, new SsrfGuard(static fn (): array => ['93.184.216.34']), static function (string $url, array $headers) use ($routes, &$calls): array|int {
            $calls[] = $path = substr($url, strlen('https://api.elevenlabs.io'));
            if ($headers['xi-api-key'] !== 'sk_dummy_eleven_key') {
                throw new \RuntimeException('header');
            }
            return $routes[$path] ?? 500;
        });
    }

    private static function elevenError(string $code, string $status, string $message = 'SECRET-BODY'): string
    {
        return (string) json_encode(['detail' => ['type' => 'authentication_error', 'code' => $code, 'status' => $status, 'message' => $message]]);
    }

    private function saveTestVoices(): void
    {
        $this->post('save_voices', ['voice_id_A' => 'va', 'voice_name_A' => 'Ann', 'authorised_A' => '1', 'voice_id_B' => 'vb', 'voice_name_B' => 'Ben', 'authorised_B' => '1']);
    }

    public function testElevenLabsErrorsGetFixedMessages(): void
    {
        $cases = [
            [401, self::elevenError('unauthorized', 'invalid_api_key'), 'says this API key is invalid'],
            [400, self::elevenError('invalid_api_key', 'invalid_api_key'), 'says this API key is invalid'],
            [401, self::elevenError('unauthorized', 'missing_permissions', 'Missing permission: user_read'), 'missing the user_read permission'],
            [401, self::elevenError('unauthorized', 'detected_unusual_activity'), 'Shared hosting IP addresses'],
            [401, self::elevenError('unauthorized', 'quota_exceeded'), 'run out of credits'],
            [402, self::elevenError('insufficient_credits', 'quota_exceeded'), 'run out of credits'],
            [403, self::elevenError('forbidden', 'forbidden'), 'IP allowlist'],
            [403, '', 'IP allowlist'],
            [401, self::elevenError('brand_new_code', 'brand_new_code'), 'error brand_new_code (HTTP 401)'],
            [401, self::elevenError('<b>Bad Code</b>', '<b>Bad Code</b>'), 'rejected this credential'],
            [401, self::elevenError('sk_dummy_eleven_key', 'sk_dummy_eleven_key'), 'rejected this credential'],
            [401, 'not json SECRET-BODY', 'rejected this credential'],
        ];
        foreach ($cases as [$status, $body, $expected]) {
            $calls = [];
            $result = $this->elevenProbe(['/v1/models' => [$status, $body]], $calls)->run('tts');
            $this->assertFalse($result['ok']);
            $this->assertStringContainsString($expected, $result['message']);
            $this->assertStringNotContainsString('SECRET-BODY', $result['message']);
            $this->assertStringNotContainsString('sk_dummy', $result['message']);
            $this->assertSame(['/v1/models'], $calls);
        }
        $unknown = ElevenLabsError::parse(self::elevenError('insufficient_permissions', 'missing_permissions', 'Missing permission: voices_reader'));
        $this->assertNull($unknown->permission);
        $this->assertStringContainsString('a permission this check needs', (string) $unknown->message(403, 'x'));
    }

    public function testElevenLabsProbeFallsBackToVoicesWithoutModelsRead(): void
    {
        $noModels = [401, self::elevenError('unauthorized', 'missing_permissions', 'Missing permission: models_read')];
        $noVoices = [401, self::elevenError('unauthorized', 'missing_permissions', 'The API key you used is missing the permission voices_read to execute this operation.')];

        $calls = [];
        $result = $this->elevenProbe(['/v1/models' => $noModels, '/v2/voices?page_size=1' => 200], $calls)->run('tts');
        $this->assertTrue($result['ok']);
        $this->assertSame(['/v1/models', '/v2/voices?page_size=1'], $calls);

        $this->saveTestVoices();
        $calls = [];
        $result = $this->elevenProbe(['/v1/models' => $noModels, '/v1/voices/va' => 200, '/v1/voices/vb' => 200], $calls)->run('tts');
        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame('verified', $this->app->setup->voices()['A']['validation_status']);

        $this->saveTestVoices();
        $result = $this->elevenProbe(['/v1/models' => 200, '/v1/voices/va' => $noVoices], $calls)->run('tts');
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('missing the voices_read permission', $result['message']);
        $this->assertSame('unverified', $this->app->setup->voices()['A']['validation_status']);

        $gone = [400, self::elevenError('voice_not_found', 'voice_not_found')];
        $result = $this->elevenProbe(['/v1/models' => 200, '/v1/voices/va' => $gone, '/v1/voices/vb' => 200], $calls)->run('tts');
        $this->assertStringContainsString('Presenter A voice was not found', $result['message']);
        $this->assertSame('failed', $this->app->setup->voices()['A']['validation_status']);
    }

    public function testApiKeysAreCleanedWhenSaved(): void
    {
        $this->post('save_credential', ['name' => 'elevenlabs', 'credential' => "\u{FEFF}\u{00A0}\u{201C} 'sk_abc123'\" \u{200B}\n"]);
        $this->assertSame('sk_abc123', $this->app->setup->store()->reveal('elevenlabs'));
        $this->assertStringContainsString('cannot contain spaces', $this->post('save_credential', ['name' => 'openai', 'credential' => 'sk abc'])->body);
        $this->app->setup->store()->put('brave', "\"brave-key\"\u{00A0}");
        $this->assertSame('brave-key', $this->app->setup->credential('brave'));
        $this->post('save_credential', ['name' => 'smtp', 'credential' => ' "mail pass" ']);
        $this->assertSame(' "mail pass" ', $this->app->setup->credential('smtp'));
        $this->assertStringContainsString('Voices read', $this->page('credentials'));
    }

    public function testSetupLeavesFixtureRunsUnpaid(): void
    {
        $this->configureResearch($this->app);
        $this->pdo->exec("UPDATE runs SET state = 'cancelled' WHERE state IN ('queued', 'running', 'waiting_retry')");
        $schedule = $this->app->settings->schedule();
        $created = $this->app->scheduler->enqueueStandard((int) $schedule['id'], '2026-10-02', $schedule);
        $this->app->worker->run(20);
        $this->assertSame([], $this->probes);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM provider_requests')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM episodes WHERE edition_id = ' . (int) $created['edition_id'])->fetchColumn());
    }
}
