<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class StagingSetupGuardTest extends TestCase
{
    public function testSetupScriptRefusesPlaceholdersWithoutPrintingSecrets(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/staging-setup.php');
        $this->assertStringContainsString('placeholder values', $source);
        $this->assertStringContainsString('owner-login.txt', $source);
        $this->assertStringNotContainsString('echo $password', $source);
        $this->assertStringNotContainsString('echo $dsn', $source);
        $this->assertStringNotContainsString('getMessage()', $source);
    }
}
