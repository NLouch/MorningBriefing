<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

use PDO;

final class Database
{
    private ?PDO $pdo;

    public function __construct(string $dsn, string $user, string $password)
    {
        if ($dsn === '') {
            throw new \RuntimeException('Database DSN is not configured.');
        }
        $this->pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->pdo->exec("SET time_zone = '+00:00'");
        $this->pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            throw new \RuntimeException('Database connection is closed.');
        }
        return $this->pdo;
    }

    public function close(): void
    {
        $this->pdo = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    public function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }
}
