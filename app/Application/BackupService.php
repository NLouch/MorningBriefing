<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Cipher;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;

final class BackupService
{
    public const AES_MARKER = 'MBBK2:';
    private const SALT_BYTES = 16;
    private readonly Cipher $cipher;

    public function __construct(
        private readonly Database $db,
        private readonly FileStore $store,
        private readonly string $encryptionKey,
        ?Cipher $cipher = null,
    ) {
        $this->cipher = $cipher ?? new Cipher();
    }

    private function aesKey(string $salt): string
    {
        return hash_hkdf('sha256', $this->encryptionKey, 32, 'morning-brief-backup-v2', $salt);
    }

    public function encrypt(#[\SensitiveParameter] string $plain): string
    {
        if ($this->encryptionKey === '') {
            throw new \RuntimeException('BACKUP_ENCRYPTION_KEY is not configured.');
        }
        if ($this->cipher->openssl) {
            $salt = random_bytes(self::SALT_BYTES);
            $sealed = $this->cipher->sealAes($plain, self::AES_MARKER, $this->aesKey($salt));
            return self::AES_MARKER . base64_encode($salt . $sealed['nonce'] . $sealed['ciphertext']);
        }
        if ($this->cipher->sodium) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, hash('sha256', $this->encryptionKey, true)));
        }
        throw new \RuntimeException('Backups need the OpenSSL or sodium PHP extension.');
    }

    /** Returns the archive contents, or null when it cannot be decrypted here. */
    public function decrypt(string $blob): ?string
    {
        if ($this->encryptionKey === '') {
            return null;
        }
        if (str_starts_with($blob, self::AES_MARKER)) {
            $raw = base64_decode(substr($blob, strlen(self::AES_MARKER)), true);
            $head = self::SALT_BYTES + Cipher::AES_NONCE_BYTES;
            if ($raw === false || strlen($raw) < $head) {
                return null;
            }
            return $this->cipher->openAes(substr($raw, $head), self::AES_MARKER, substr($raw, self::SALT_BYTES, Cipher::AES_NONCE_BYTES), $this->aesKey(substr($raw, 0, self::SALT_BYTES)));
        }
        $raw = base64_decode($blob, true);
        if (!$this->cipher->sodium || $raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            hash('sha256', $this->encryptionKey, true),
        );
        return $plain === false ? null : $plain;
    }

    /** @return array<string, mixed> */
    public function create(): array
    {
        if ($this->encryptionKey === '') {
            throw new \RuntimeException('BACKUP_ENCRYPTION_KEY is not configured.');
        }
        $tables = $this->db->pdo()->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $dump = ['created_at' => gmdate('c'), 'tables' => []];
        $dump['excluded_tables'] = ['credentials'];
        foreach ($tables as $table) {
            if ($table === 'credentials') {
                // Provider credentials stay out of archives and are re-entered after a restore.
                continue;
            }
            $dump['tables'][$table] = $this->db->pdo()->query('SELECT * FROM `' . str_replace('`', '', (string) $table) . '`')->fetchAll();
        }
        $json = json_encode($dump, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Unable to encode backup.');
        }
        $blob = $this->encrypt($json);
        $name = 'backups/backup-' . gmdate('Ymd-His') . '.bin';
        $this->store->writeAtomic($name, $blob);
        if ($this->decrypt((string) file_get_contents($this->store->resolve($name))) !== $json) {
            throw new \RuntimeException('The backup could not be verified after writing.');
        }
        $sha = hash('sha256', $blob);
        $manifest = [
            'file' => $name,
            'sha256' => $sha,
            'bytes' => strlen($blob),
            'format' => str_starts_with($blob, self::AES_MARKER) ? 'aes-256-gcm-v2' : 'sodium-secretbox-v1',
            'offhost' => false,
            'disaster_recovery' => false,
            'note' => 'Local encrypted backup only. Off-host destination is deferred.',
        ];
        $manifestName = 'manifests/' . basename($name) . '.json';
        $this->store->writeAtomic($manifestName, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        $this->db->pdo()->prepare(
            'INSERT INTO backups (manifest_path, created_at, type, verified_at, size, status, encryption_key_id, retention_until)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $manifestName,
            $this->db->now(),
            'manual',
            $this->db->now(),
            strlen($blob),
            'verified_local',
            'local-1',
            (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+30 days')->format('Y-m-d H:i:s.u'),
        ]);
        return $manifest;
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->db->pdo()->query('SELECT * FROM backups ORDER BY id DESC')->fetchAll();
    }
}
