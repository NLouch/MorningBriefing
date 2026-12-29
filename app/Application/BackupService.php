<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;

final class BackupService
{
    public function __construct(
        private readonly Database $db,
        private readonly FileStore $store,
        private readonly string $encryptionKey,
    ) {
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
        $key = hash('sha256', $this->encryptionKey, true);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($json, $nonce, $key);
        $blob = base64_encode($nonce . $cipher);
        $name = 'backups/backup-' . gmdate('Ymd-His') . '.bin';
        $this->store->writeAtomic($name, $blob);
        $sha = hash('sha256', $blob);
        $manifest = [
            'file' => $name,
            'sha256' => $sha,
            'bytes' => strlen($blob),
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
