<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Deploy\StagingDatabase;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StagingDatabaseTest extends TestCase
{
    public function testHostKindDoesNotNeedTheDatabaseName(): void
    {
        $this->assertSame('localhost', StagingDatabase::hostKind('mysql:host=localhost;dbname=example;charset=utf8mb4'));
        $this->assertSame('127.0.0.1', StagingDatabase::hostKind('mysql:host=127.0.0.1;dbname=example;charset=utf8mb4'));
        $this->assertSame('remote', StagingDatabase::hostKind('mysql:host=srv123.hstgr.io;dbname=example;charset=utf8mb4'));
        $this->assertSame('missing', StagingDatabase::hostKind('mysql:dbname=example;charset=utf8mb4'));
        $this->assertTrue(StagingDatabase::hasDatabaseName('mysql:host=localhost;dbname=example;charset=utf8mb4'));
        $this->assertFalse(StagingDatabase::hasDatabaseName('mysql:host=localhost;charset=utf8mb4'));
    }

    public function testSafeReasonHidesCredentials(): void
    {
        $denied = new PDOException('SQLSTATE[28000] [1045] Access denied for user \'secret-user\'@\'localhost\' (using password: YES)');
        $denied->errorInfo = ['28000', 1045, 'Access denied'];
        $this->assertSame('The database refused the username or password.', StagingDatabase::safeReason($denied));
        $this->assertStringNotContainsString('secret-user', StagingDatabase::safeReason($denied));

        $missing = new PDOException('SQLSTATE[HY000] [1049] Unknown database \'secret-db\'');
        $this->assertSame('The database name in the DSN does not exist on this account.', StagingDatabase::safeReason($missing));
        $this->assertStringNotContainsString('secret-db', StagingDatabase::safeReason($missing));

        $migration = new RuntimeException('Migration 001_foundation.sql failed: syntax error');
        $this->assertSame('The database login worked, but a migration failed.', StagingDatabase::safeReason($migration));
    }
}
