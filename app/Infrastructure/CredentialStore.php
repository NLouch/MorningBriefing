<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

/** AEAD-encrypted provider credentials. Plaintext never leaves this class except through reveal(). */
final class CredentialStore
{
    public const MIN_KEY_LENGTH = 32;
    public const SODIUM_VERSION = 1;
    public const AES_VERSION = 2;

    private readonly Cipher $cipher;
    private readonly ?string $aesKey;
    private readonly ?string $sodiumKey;
    private readonly ?string $problem;

    public function __construct(private readonly Database $db, #[\SensitiveParameter] string $secret, array $otherSecrets = [], ?string $keyProblem = null, public readonly string $source = 'config', ?Cipher $cipher = null)
    {
        $this->cipher = $cipher ?? new Cipher();
        $secret = trim($secret);
        $this->problem = match (true) {
            !$this->cipher->available() => 'Neither the OpenSSL nor the sodium PHP extension is available.',
            $keyProblem !== null => $keyProblem,
            $secret === '' => 'No credential encryption key is configured on the server.',
            strlen($secret) < self::MIN_KEY_LENGTH || str_starts_with($secret, 'GENERATE_') => 'The credential encryption key must be a unique value of at least 32 characters.',
            in_array($secret, array_map('trim', $otherSecrets), true) => 'The credential encryption key must differ from the app and backup keys.',
            default => null,
        };
        $ready = $this->problem === null;
        $this->aesKey = $ready && $this->cipher->openssl ? hash_hkdf('sha256', $secret, 32, 'morning-brief-credentials-v2') : null;
        $this->sodiumKey = $ready && $this->cipher->sodium ? sodium_crypto_generichash('morning-brief-credentials:' . $secret, '', 32) : null;
    }

    public function available(): bool
    {
        return $this->problem === null;
    }

    public function problem(): ?string
    {
        return $this->problem;
    }

    public function put(string $name, #[\SensitiveParameter] string $value): void
    {
        if (!$this->available()) {
            throw new \RuntimeException((string) $this->problem);
        }
        if ($value === '' || strlen($value) > 2000) {
            throw new \InvalidArgumentException('A credential must be between 1 and 2000 characters.');
        }
        if ($this->aesKey !== null) {
            ['nonce' => $nonce, 'ciphertext' => $cipher] = $this->cipher->sealAes($value, $name, $this->aesKey);
            $version = self::AES_VERSION;
        } else {
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($value, $name, $nonce, (string) $this->sodiumKey);
            $version = self::SODIUM_VERSION;
        }
        $now = $this->db->now();
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO credentials (name, ciphertext, nonce, key_version, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE ciphertext = VALUES(ciphertext), nonce = VALUES(nonce), key_version = VALUES(key_version), updated_at = VALUES(updated_at)'
        );
        $stmt->bindValue(1, $name);
        $stmt->bindValue(2, $cipher, \PDO::PARAM_LOB);
        $stmt->bindValue(3, $nonce, \PDO::PARAM_LOB);
        $stmt->bindValue(4, $version, \PDO::PARAM_INT);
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
        if (!$this->available()) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare('SELECT ciphertext, nonce, key_version FROM credentials WHERE name = ?');
        $stmt->execute([$name]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $ciphertext = (string) $row['ciphertext'];
        $nonce = (string) $row['nonce'];
        $version = (int) $row['key_version'];
        if ($version === self::AES_VERSION && $this->aesKey !== null) {
            return $this->cipher->openAes($ciphertext, $name, $nonce, $this->aesKey);
        }
        if ($version === self::SODIUM_VERSION && $this->sodiumKey !== null && strlen($nonce) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $name, $nonce, $this->sodiumKey);
            return $plain === false ? null : $plain;
        }
        return null;
    }
}
