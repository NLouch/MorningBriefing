<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

use PDO;

final class Migrator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $directory,
    ) {
    }

    /** @return list<string> */
    public function migrate(): array
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(80) NOT NULL,
                applied_at DATETIME(6) NOT NULL,
                PRIMARY KEY (version)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $applied = $this->pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $appliedMap = array_fill_keys($applied, true);
        $files = glob($this->directory . '/*.sql') ?: [];
        sort($files, SORT_STRING);
        $ran = [];
        foreach ($files as $file) {
            $version = basename($file);
            if (isset($appliedMap[$version])) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException('Unable to read migration ' . $version);
            }
            try {
                foreach ($this->statements($sql) as $statement) {
                    $this->pdo->exec($statement);
                }
                $stmt = $this->pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, UTC_TIMESTAMP(6))');
                $stmt->execute([$version]);
                $ran[] = $version;
            } catch (\Throwable $e) {
                throw new \RuntimeException('Migration ' . $version . ' failed: ' . $e->getMessage(), 0, $e);
            }
        }
        return $ran;
    }

    /** @return list<string> */
    private function statements(string $sql): array
    {
        $parts = preg_split('/;\s*\n/', $sql) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $trimmed = trim($part);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                $trimmed = trim(preg_replace('/^--.*$/m', '', $trimmed) ?? '');
            }
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }
        return $out;
    }
}
