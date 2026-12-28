<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Audio\FixtureJoin;
use MorningBrief\Domain\Audio\FixtureTone;
use PHPUnit\Framework\TestCase;

final class FixtureJoinTest extends TestCase
{
    public function testJoinsFixtureTonesWithAGap(): void
    {
        $joined = FixtureJoin::concat([
            FixtureTone::wav(1200, 440),
            FixtureTone::wav(1200, 587),
        ], 350);
        $this->assertSame('RIFF', substr($joined, 0, 4));
        $this->assertSame(2750, FixtureJoin::durationMs($joined));
        $this->assertGreaterThan(strlen(FixtureTone::wav(1200, 440)), strlen($joined));
    }
}
