<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Deploy\StagingPaths;
use MorningBrief\Env;
use PHPUnit\Framework\TestCase;

final class EnvAndStagingPathsTest extends TestCase
{
    public function testEnvFileDoesNotOverrideExistingValues(): void
    {
        $path = sys_get_temp_dir() . '/mb-env-' . bin2hex(random_bytes(4));
        file_put_contents($path, "MB_TEST_KEEP=from-file\nMB_TEST_NEW=loaded\n# comment\nBAD KEY=no\n");
        putenv('MB_TEST_KEEP=already');
        $_ENV['MB_TEST_KEEP'] = 'already';
        Env::loadFile($path);
        unlink($path);
        $this->assertSame('already', getenv('MB_TEST_KEEP'));
        $this->assertSame('loaded', getenv('MB_TEST_NEW'));
        putenv('MB_TEST_KEEP');
        putenv('MB_TEST_NEW');
        unset($_ENV['MB_TEST_KEEP'], $_ENV['MB_TEST_NEW'], $_SERVER['MB_TEST_KEEP'], $_SERVER['MB_TEST_NEW']);
    }

    public function testStagingPathsStayOffTheHoldingFolder(): void
    {
        $paths = StagingPaths::fromHoldingPath('domains/niklouch.com/public_html/projects/MorningBriefing');
        $this->assertSame('domains/niklouch.com/public_html/projects/MorningBriefing', $paths['holding']);
        $this->assertSame('domains/niklouch.com/public_html/projects/MorningBriefing-staging', $paths['public']);
        $this->assertSame('domains/niklouch.com/morning-brief/staging', $paths['private']);
        $this->assertNotSame($paths['holding'], $paths['public']);
    }

    public function testStagingPathsRejectOtherFolders(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StagingPaths::fromHoldingPath('domains/niklouch.com/public_html/projects/Other');
    }
}
