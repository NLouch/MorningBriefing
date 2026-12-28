<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Domain\Budget\Money;
use PHPUnit\Framework\TestCase;

final class BackupAndBudgetTest extends TestCase
{
    public function testUnknownBudgetLimitBlocksSpend(): void
    {
        $this->assertTrue(Money::wouldExceed(null, 0, 0, 1));
        $this->assertTrue(Money::wouldExceed(100, 50, 40, 20));
        $this->assertFalse(Money::wouldExceed(100, 10, 10, 10));
    }

    public function testLocalBackupIsEncryptedAndNotClaimedAsDisasterRecovery(): void
    {
        $app = mb_boot();
        $manifest = $app->backup->create();
        $this->assertFalse($manifest['offhost']);
        $this->assertFalse($manifest['disaster_recovery']);
        $path = $app->store->resolve($manifest['file']);
        $blob = file_get_contents($path);
        $this->assertNotFalse($blob);
        $this->assertStringNotContainsString('typed_value', (string) $blob);
    }
}
