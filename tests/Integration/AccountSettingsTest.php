<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\App;
use MorningBrief\Http\Request;
use PHPUnit\Framework\TestCase;

final class AccountSettingsTest extends TestCase
{
    private const CSRF = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const USERNAME = 'nik';
    private const PASSWORD = 'correct-horse-battery';

    private App $app;
    private string $session;

    protected function setUp(): void
    {
        $this->app = mb_boot();
        $this->resetOwner();
        $this->session = $this->app->auth->issueSession(1);
    }

    protected function tearDown(): void
    {
        $this->resetOwner();
    }

    public function testAccountPageShowsTheCurrentUsername(): void
    {
        $body = $this->page('/admin/account');
        $this->assertStringContainsString('Signed in as', $body);
        $this->assertStringContainsString(self::USERNAME, $body);
        $this->assertStringContainsString('href="/admin/account" aria-current="page"', $body);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/', $body);
        $this->assertDoesNotMatchRegularExpression('/\sstyle=|<style|\son[a-z]+=/i', $body);
    }

    public function testWrongCurrentPasswordIsRejected(): void
    {
        $response = $this->save([
            'current_password' => 'not-the-password',
            'username' => 'editor',
            'password' => 'new-horse-battery',
            'password_confirm' => 'new-horse-battery',
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('The current password was not recognised.', $response->body);
        $this->assertSame(self::USERNAME, $this->ownerUsername());
        $this->assertNotNull($this->app->auth->attempt(self::USERNAME, self::PASSWORD, '127.0.0.1'));
        $this->assertNull($this->app->auth->attempt('editor', 'new-horse-battery', '127.0.0.1'));
        $this->assertAuditHasNoSecrets(['not-the-password', 'new-horse-battery']);
    }

    public function testWeakPasswordIsRejected(): void
    {
        $response = $this->save([
            'current_password' => self::PASSWORD,
            'username' => self::USERNAME,
            'password' => 'short',
            'password_confirm' => 'short',
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('Password must be at least 12 characters.', $response->body);
        $this->assertNotNull($this->app->auth->attempt(self::USERNAME, self::PASSWORD, '127.0.0.1'));
        $this->assertNull($this->app->auth->attempt(self::USERNAME, 'short', '127.0.0.1'));
        $this->assertAuditHasNoSecrets(['short', self::PASSWORD]);
    }

    public function testUsernameChangeKeepsTheCurrentSession(): void
    {
        $response = $this->save([
            'current_password' => self::PASSWORD,
            'username' => 'editor',
            'password' => '',
            'password_confirm' => '',
        ]);
        $this->assertSame(303, $response->status);
        $this->assertStringContainsString('/admin/account?saved=1', $response->headers['Location']);
        $this->assertSame('editor', $this->ownerUsername());
        $this->assertNull($this->app->auth->attempt(self::USERNAME, self::PASSWORD, '127.0.0.1'));
        $this->assertNotNull($this->app->auth->attempt('editor', self::PASSWORD, '127.0.0.1'));

        $page = $this->app->handle($this->request('GET', '/admin/account', [], [
            'saved' => '1',
        ]));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Account updated. Other signed-in sessions were signed out.', $page->body);
        $this->assertStringContainsString('editor', $page->body);
        $this->assertAuditEvent('account.updated');
        $this->assertAuditHasNoSecrets([self::PASSWORD]);
    }

    public function testPasswordChangeAndLoginWithTheNewPassword(): void
    {
        $new = 'fresh-horse-battery';
        $response = $this->save([
            'current_password' => self::PASSWORD,
            'username' => self::USERNAME,
            'password' => $new,
            'password_confirm' => $new,
        ]);
        $this->assertSame(303, $response->status);
        $this->assertNull($this->app->auth->attempt(self::USERNAME, self::PASSWORD, '127.0.0.1'));
        $this->assertNotNull($this->app->auth->attempt(self::USERNAME, $new, '127.0.0.1'));

        $login = $this->app->handle(new Request('POST', '/login', [], [
            'username' => self::USERNAME,
            'password' => $new,
            '_csrf' => $this->token(),
            'next' => '/',
        ], ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => 'POST'], ['mb_csrf' => self::CSRF]));
        $this->assertSame(303, $login->status);
        $this->assertAuditHasNoSecrets([self::PASSWORD, $new]);
    }

    public function testOtherSessionsAreRevoked(): void
    {
        $other = $this->app->auth->issueSession(1);
        $this->assertNotNull($this->app->auth->userForSession($other));
        $response = $this->save([
            'current_password' => self::PASSWORD,
            'username' => self::USERNAME,
            'password' => 'fresh-horse-battery',
            'password_confirm' => 'fresh-horse-battery',
        ]);
        $this->assertSame(303, $response->status);
        $this->assertNotNull($this->app->auth->userForSession($this->session));
        $this->assertNull($this->app->auth->userForSession($other));

        $blocked = $this->app->handle(new Request('GET', '/admin/account', [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'GET',
        ], ['mb_session' => $other, 'mb_csrf' => self::CSRF]));
        $this->assertSame(303, $blocked->status);
        $this->assertStringContainsString('/login', $blocked->headers['Location']);
    }

    public function testCsrfIsRejected(): void
    {
        $response = $this->app->handle($this->request('POST', '/admin/account', [
            '_csrf' => 'stale',
            'current_password' => self::PASSWORD,
            'username' => 'editor',
            'password' => '',
            'password_confirm' => '',
        ]));
        $this->assertSame(419, $response->status);
        $this->assertSame(self::USERNAME, $this->ownerUsername());
        $this->assertNotNull($this->app->auth->userForSession($this->session));
    }

    public function testTakenUsernameIsRejected(): void
    {
        $now = $this->app->db->now();
        $this->app->db->pdo()->prepare('INSERT INTO users (username, password_hash, active, created_at, password_changed_at) VALUES (?, ?, 0, ?, ?)')
            ->execute(['taken-name', password_hash('unused-password-12', PASSWORD_DEFAULT), $now, $now]);
        $response = $this->save([
            'current_password' => self::PASSWORD,
            'username' => 'taken-name',
            'password' => '',
            'password_confirm' => '',
        ]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('That username is already taken.', $response->body);
        $this->assertSame(self::USERNAME, $this->ownerUsername());
    }

    /** @param array<string, string> $fields */
    private function save(array $fields): \MorningBrief\Http\Response
    {
        return $this->app->handle($this->request('POST', '/admin/account', $fields + ['_csrf' => $this->token()]));
    }

    /** @param array<string, string> $cookiesQuery */
    private function page(string $path): string
    {
        $response = $this->app->handle($this->request('GET', $path));
        $this->assertSame(200, $response->status, $path);
        return $response->body;
    }

    /** @param array<string, mixed> $post @param array<string, string> $query */
    private function request(string $method, string $path, array $post = [], array $query = []): Request
    {
        return new Request($method, $path, $query, $post, [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => $method,
        ], [
            'mb_session' => $this->session,
            'mb_csrf' => self::CSRF,
        ]);
    }

    private function token(): string
    {
        return hash_hmac('sha256', self::CSRF, (string) $this->app->config['key']);
    }

    private function ownerUsername(): string
    {
        return (string) $this->app->db->pdo()->query('SELECT username FROM users WHERE id = 1')->fetchColumn();
    }

    private function assertAuditEvent(string $event): void
    {
        $stmt = $this->app->db->pdo()->prepare('SELECT COUNT(*) FROM audit_events WHERE event = ?');
        $stmt->execute([$event]);
        $this->assertGreaterThan(0, (int) $stmt->fetchColumn());
    }

    /** @param list<string> $secrets */
    private function assertAuditHasNoSecrets(array $secrets): void
    {
        $rows = $this->app->db->pdo()->query('SELECT event, entity_id, redacted_details_json FROM audit_events')->fetchAll();
        $blob = json_encode($rows) ?: '';
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $blob);
        }
    }

    private function resetOwner(): void
    {
        $pdo = $this->app->db->pdo();
        $pdo->exec('DELETE FROM sessions');
        $pdo->exec('DELETE FROM login_attempts');
        $pdo->exec("DELETE FROM users WHERE id <> 1");
        if (!$this->app->auth->ownerExists()) {
            $this->app->auth->createOwner(self::USERNAME, self::PASSWORD);
            return;
        }
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $pdo->prepare('UPDATE users SET username = ?, password_hash = ?, active = 1, password_changed_at = ? WHERE id = 1')
            ->execute([self::USERNAME, password_hash(self::PASSWORD, $algo), $this->app->db->now()]);
    }
}
