<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Database;

final class AuthService
{
    public const USERNAME_MAX = 80;

    public function __construct(
        private readonly Database $db,
        private readonly int $passwordMin,
        private readonly int $maxAttempts,
        private readonly int $windowSeconds,
        private readonly int $idleSeconds,
        private readonly int $absoluteSeconds,
    ) {
    }

    public function passwordMin(): int
    {
        return $this->passwordMin;
    }

    public function ownerExists(): bool
    {
        return (int) $this->db->pdo()->query('SELECT COUNT(*) FROM users WHERE active = 1')->fetchColumn() > 0;
    }

    public function createOwner(string $username, string $password): void
    {
        if ($this->ownerExists()) {
            throw new \RuntimeException('An owner account already exists.');
        }
        $username = $this->normaliseUsername($username);
        $this->assertPassword($password);
        $stmt = $this->db->pdo()->prepare('INSERT INTO users (username, password_hash, active, created_at, password_changed_at) VALUES (?, ?, 1, ?, ?)');
        $now = $this->db->now();
        $stmt->execute([$username, $this->hashPassword($password), $now, $now]);
    }

    /**
     * Change the signed-in owner's username, password, or both.
     *
     * @return array{username:string,username_changed:bool,password_changed:bool}
     */
    public function updateAccount(int $userId, string $currentPassword, string $newUsername, string $newPassword, string $confirmPassword, string $ip): array
    {
        $user = $this->activeUser($userId);
        if ($user === null) {
            throw new \InvalidArgumentException('That account is not available.');
        }
        $check = $this->checkPassword($user, $currentPassword, $ip);
        if ($check === 'locked') {
            throw new \InvalidArgumentException('Too many attempts. Try again later.');
        }
        if ($check !== 'ok') {
            throw new \InvalidArgumentException('The current password was not recognised.');
        }

        $currentUsername = (string) $user['username'];
        $username = $newUsername === '' ? $currentUsername : $this->normaliseUsername($newUsername);
        $usernameChanged = $username !== $currentUsername;
        $passwordChanged = $newPassword !== '' || $confirmPassword !== '';

        if (!$usernameChanged && !$passwordChanged) {
            throw new \InvalidArgumentException('Enter a new username, a new password, or both.');
        }
        if ($passwordChanged) {
            if ($newPassword !== $confirmPassword) {
                throw new \InvalidArgumentException('The new passwords do not match.');
            }
            $this->assertPassword($newPassword);
        }
        if ($usernameChanged && $this->usernameTaken($username, $userId)) {
            throw new \InvalidArgumentException('That username is already taken.');
        }

        $now = $this->db->now();
        try {
            if ($usernameChanged && $passwordChanged) {
                $stmt = $this->db->pdo()->prepare('UPDATE users SET username = ?, password_hash = ?, password_changed_at = ? WHERE id = ? AND active = 1');
                $stmt->execute([$username, $this->hashPassword($newPassword), $now, $userId]);
            } elseif ($usernameChanged) {
                $stmt = $this->db->pdo()->prepare('UPDATE users SET username = ? WHERE id = ? AND active = 1');
                $stmt->execute([$username, $userId]);
            } else {
                $stmt = $this->db->pdo()->prepare('UPDATE users SET password_hash = ?, password_changed_at = ? WHERE id = ? AND active = 1');
                $stmt->execute([$this->hashPassword($newPassword), $now, $userId]);
            }
        } catch (\PDOException $e) {
            if ($this->isDuplicateUsername($e)) {
                throw new \InvalidArgumentException('That username is already taken.');
            }
            throw $e;
        }

        return [
            'username' => $username,
            'username_changed' => $usernameChanged,
            'password_changed' => $passwordChanged,
        ];
    }

    public function attempt(string $username, string $password, string $ip): ?array
    {
        $norm = mb_strtolower(trim($username));
        $ipHash = hash('sha256', $ip);
        if ($this->tooManyAttempts($norm, $ipHash)) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare('SELECT * FROM users WHERE username = ? AND active = 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        $ok = is_array($user) && password_verify($password, (string) $user['password_hash']);
        $ins = $this->db->pdo()->prepare('INSERT INTO login_attempts (username_norm, ip_hash, attempted_at, succeeded) VALUES (?, ?, ?, ?)');
        $ins->execute([$norm, $ipHash, $this->db->now(), $ok ? 1 : 0]);
        if (!$ok) {
            return null;
        }
        if (password_needs_rehash((string) $user['password_hash'], $this->passwordAlgo())) {
            $re = $this->db->pdo()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $re->execute([$this->hashPassword($password), $user['id']]);
        }
        $upd = $this->db->pdo()->prepare('UPDATE users SET last_login_at = ? WHERE id = ?');
        $upd->execute([$this->db->now(), $user['id']]);
        return $user;
    }

    public function issueSession(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $expires = $now->modify('+' . $this->absoluteSeconds . ' seconds');
        $stmt = $this->db->pdo()->prepare('INSERT INTO sessions (id_hash, user_id, created_at, last_seen_at, expires_at) VALUES (?, ?, ?, ?, ?)');
        $stamp = $now->format('Y-m-d H:i:s.u');
        $stmt->execute([hash('sha256', $token), $userId, $stamp, $stamp, $expires->format('Y-m-d H:i:s.u')]);
        return $token;
    }

    public function userForSession(?string $token): ?array
    {
        if ($token === null || $token === '') {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT u.*, s.created_at AS session_created, s.last_seen_at, s.expires_at, s.revoked_at
             FROM sessions s JOIN users u ON u.id = s.user_id
             WHERE s.id_hash = ?'
        );
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();
        if (!is_array($row) || $row['revoked_at'] !== null || !(int) $row['active']) {
            return null;
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $expires = new \DateTimeImmutable((string) $row['expires_at'], new \DateTimeZone('UTC'));
        $last = new \DateTimeImmutable((string) $row['last_seen_at'], new \DateTimeZone('UTC'));
        if ($now > $expires || ($now->getTimestamp() - $last->getTimestamp()) > $this->idleSeconds) {
            $this->revoke($token);
            return null;
        }
        $upd = $this->db->pdo()->prepare('UPDATE sessions SET last_seen_at = ? WHERE id_hash = ?');
        $upd->execute([$this->db->now(), hash('sha256', $token)]);
        return $row;
    }

    public function revoke(?string $token): void
    {
        if ($token === null || $token === '') {
            return;
        }
        $stmt = $this->db->pdo()->prepare('UPDATE sessions SET revoked_at = ? WHERE id_hash = ?');
        $stmt->execute([$this->db->now(), hash('sha256', $token)]);
    }

    public function revokeAll(int $userId): void
    {
        $stmt = $this->db->pdo()->prepare('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL');
        $stmt->execute([$this->db->now(), $userId]);
    }

    public function revokeAllExcept(int $userId, ?string $keepToken): void
    {
        if ($keepToken === null || $keepToken === '') {
            $this->revokeAll($userId);
            return;
        }
        $stmt = $this->db->pdo()->prepare('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL AND id_hash <> ?');
        $stmt->execute([$this->db->now(), $userId, hash('sha256', $keepToken)]);
    }

    /** @return array<string, mixed>|null */
    public function activeUser(int $userId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function normaliseUsername(string $username): string
    {
        $username = trim($username);
        if ($username === '') {
            throw new \InvalidArgumentException('Enter a username.');
        }
        if (mb_strlen($username) > self::USERNAME_MAX) {
            throw new \InvalidArgumentException('Username must be at most ' . self::USERNAME_MAX . ' characters.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $username) === 1) {
            throw new \InvalidArgumentException('Username cannot contain control characters.');
        }
        return $username;
    }

    /** @param array<string, mixed> $user @return 'ok'|'invalid'|'locked' */
    private function checkPassword(array $user, string $password, string $ip): string
    {
        $norm = mb_strtolower(trim((string) $user['username']));
        $ipHash = hash('sha256', $ip);
        if ($this->tooManyAttempts($norm, $ipHash)) {
            return 'locked';
        }
        $ok = $password !== '' && password_verify($password, (string) $user['password_hash']);
        $ins = $this->db->pdo()->prepare('INSERT INTO login_attempts (username_norm, ip_hash, attempted_at, succeeded) VALUES (?, ?, ?, ?)');
        $ins->execute([$norm, $ipHash, $this->db->now(), $ok ? 1 : 0]);
        return $ok ? 'ok' : 'invalid';
    }

    private function assertPassword(string $password): void
    {
        if (mb_strlen($password) < $this->passwordMin) {
            throw new \InvalidArgumentException('Password must be at least ' . $this->passwordMin . ' characters.');
        }
    }

    private function hashPassword(#[\SensitiveParameter] string $password): string
    {
        return password_hash($password, $this->passwordAlgo());
    }

    private function passwordAlgo(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    private function usernameTaken(string $username, int $exceptUserId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
        $stmt->execute([$username, $exceptUserId]);
        return $stmt->fetch() !== false;
    }

    private function isDuplicateUsername(\PDOException $e): bool
    {
        return $e->getCode() === '23000' || str_contains($e->getMessage(), 'users_username');
    }

    private function tooManyAttempts(string $username, string $ipHash): bool
    {
        $since = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . $this->windowSeconds . ' seconds')
            ->format('Y-m-d H:i:s.u');
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE succeeded = 0 AND attempted_at >= ? AND (username_norm = ? OR ip_hash = ?)'
        );
        $stmt->execute([$since, $username, $ipHash]);
        return (int) $stmt->fetchColumn() >= $this->maxAttempts;
    }
}
