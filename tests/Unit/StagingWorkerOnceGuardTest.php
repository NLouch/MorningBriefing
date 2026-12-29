<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class StagingWorkerOnceGuardTest extends TestCase
{
    public function testDeployRunsSchedulerAndWorkerOnceWithoutTouchingTheHoldingFolder(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/php-staging.sh');
        $this->assertStringContainsString('bin/scheduler.php', $source);
        $this->assertStringContainsString('bin/worker.php --max-seconds=120', $source);
        $this->assertStringContainsString('worker-once.stamp', $source);
        $this->assertStringContainsString('bin/scheduler.php --ignore-time', $source);
        $this->assertStringContainsString('worker-now.stamp', $source);
        $this->assertStringContainsString('bin/requeue-research.php', $source);
        $this->assertStringContainsString('worker-research.stamp', $source);
        $this->assertStringContainsString('bin/requeue-script.php', $source);
        $this->assertStringContainsString('worker-script.stamp', $source);
        $this->assertStringContainsString('bin/requeue-synthesise.php', $source);
        $this->assertStringContainsString('worker-synthesise.stamp', $source);
        $this->assertStringContainsString('bin/requeue-assemble.php', $source);
        $this->assertStringContainsString('worker-assemble.stamp', $source);
        $this->assertStringContainsString('bin/requeue-artwork.php', $source);
        $this->assertStringContainsString('worker-artwork.stamp', $source);
        $this->assertStringContainsString('bin/requeue-package.php', $source);
        $this->assertStringContainsString('worker-package.stamp', $source);
        $this->assertStringContainsString('bin/requeue-validate.php', $source);
        $this->assertStringContainsString('worker-validate.stamp', $source);
        $this->assertStringContainsString('for attempt in 1 2 3 4; do', $source);
        $this->assertStringContainsString('::error::Could not read the SSH host key from $HOST:$PORT.', $source);
        $this->assertStringContainsString('app bin config database resources storage vendor', $source);
        $this->assertStringContainsString('morning-brief/staging', $source);
        $this->assertStringContainsString('Refusing to deploy PHP onto the live holding folder.', $source);
        $this->assertStringNotContainsString('config/local.php', substr($source, (int) strpos($source, 'Running staging scheduler')));
        $this->assertStringNotContainsString('crontab', $source);
    }
}
