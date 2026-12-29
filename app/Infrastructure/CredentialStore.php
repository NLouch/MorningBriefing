<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

/** AEAD-encrypted provider credentials. Plaintext never leaves this class except through reveal(). */
final class CredentialStore
{
    public const MIN_KEY_LENGTH = 32;
    private const KEY_VERSION = 1;

    private readonly ?string $key;
    private readonly ?string $problem;

    public function __construct(private readonly Database $db, #[\SensitiveParameter] string $secret, array $otherSecrets = [], ?string $keyProblem = null, public readonly string $source = 'config')
    {
        $secret = trim($secret);
        $this->problem = match (true) {
            !function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt') => 'The sodium PHP extension is not available.',
            $keyProblem !== null => $keyProblem,
            $secret === '' => 'No credential encryption key is configured on the server.',
            strlen($secret) < self::MIN_KEY_LENGTH || str_starts_with($secret, 'GENERATE_') => 'The credential encryption key must be a unique value of at least 32 characters.',
            in_array($secret, array_map('trim', $otherSecrets), true) => 'The credential encryption key must differ from the app and backup keys.',
            default => null,
        };
        $this->key = $this->problem === null ? sodium_crypto_generichash('morning-brief-credentials:' . $secret, '', 32) : null;
    }

    public function available(): bool
    {
        return $this->key !== null;
    }

    public function problem(): ?string
    {
        return $this->problem;
    }

    public function put(string $name, #[\SensitiveParameter] string $value): void
    {
        if ($this->key === null) {
            throw new \RuntimeException((string) $this->problem);
        }
        if ($value === '' || strlen($value) > 2000) {
            throw new \InvalidArgumentException('A credential must be between 1 and 2000 characters.');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($value, $name, $nonce, $this->key);
        $now = $this->db->now();
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO credentials (name, ciphertext, nonce, key_version, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE ciphertext = VALUES(ciphertext), nonce = VALUES(nonce), key_version = VALUES(key_version), updated_at = VALUES(updated_at)'
        );
        $stmt->bindValue(1, $name);
        $stmt->bindValue(2, $cipher, \PDO::PARAM_LOB);
        $stmt->bindValue(3, $nonce, \PDO::PARAM_LOB);
        $stmt->bindValue(4, self::KEY_VERSION, \PDO::PARAM_INT);
        $stmt->bindValue(5, $now);
        $stmt->bindValue(6, $now);
        $stmt->execute();
    }

    public function remove(string $name): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM credentials WHERE name = ?');
        $stmt->execute([$name]);
        return $stmt->rowCount() > 0;
    }

    /** @return array<string, string> Stored credential names and when each was saved. */
    public function saved(): array
    {
        return $this->db->pdo()->query('SELECT name, updated_at FROM credentials')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /** Returns the plaintext for server-side use, or null when absent or unreadable. */
    public function reveal(string $name): ?string
    {
        if ($this->key === null) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare('SELECT ciphertext, nonce, key_version FROM credentials WHERE name = ?');
        $stmt->execute([$name]);
        $row = $stmt->fetch();
        if ($row === false || (int) $row['key_version'] !== self::KEY_VERSION || strlen((string) $row['nonce']) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            return null;
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt((string) $row['ciphertext'], $name, (string) $row['nonce'], $this->key);
        return $plain === false ? null : $plain;
    }
}
