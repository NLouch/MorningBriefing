<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Database;

final class AuthService
{
    public function __construct(
        private readonly Database $db,
        private readonly int $passwordMin,
        private readonly int $maxAttempts,
        private readonly int $windowSeconds,
        private readonly int $idleSeconds,
        private readonly int $absoluteSeconds,
    ) {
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
        if (mb_strlen($password) < $this->passwordMin) {
            throw new \InvalidArgumentException('Password must be at least ' . $this->passwordMin . ' characters.');
        }
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $stmt = $this->db->pdo()->prepare('INSERT INTO users (username, password_hash, active, created_at, password_changed_at) VALUES (?, ?, 1, ?, ?)');
        $now = $this->db->now();
        $stmt->execute([$username, password_hash($password, $algo), $now, $now]);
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
        if (password_needs_rehash((string) $user['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
            $re = $this->db->pdo()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $re->execute([password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT), $user['id']]);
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
