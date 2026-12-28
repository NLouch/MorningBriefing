<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Schedule\LondonSchedule;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase
{
    public function testResolvesStandardWinterMorning(): void
    {
        $schedule = new LondonSchedule();
        $resolved = $schedule->resolveLocal('2026-01-15', '04:30');
        $utc = $resolved->setTimezone(new \DateTimeZone('UTC'));
        $this->assertSame('04:30', $resolved->format('H:i'));
        $this->assertSame('04:30', $utc->format('H:i'));
    }

    public function testSpringForwardUsesNextValidTime(): void
    {
        $schedule = new LondonSchedule();
        $resolved = $schedule->resolveLocal('2026-03-29', '01:30');
        $this->assertSame('2026-03-29', $resolved->format('Y-m-d'));
        $this->assertNotSame('01:30', $resolved->format('H:i'));
    }

    public function testAutumnUsesFirstOccurrence(): void
    {
        $schedule = new LondonSchedule();
        $resolved = $schedule->resolveLocal('2026-10-25', '01:30');
        $this->assertSame('01:30', $resolved->format('H:i'));
        $this->assertSame('+01:00', $resolved->format('P'));
    }

    public function testStandardInstanceKeyIsStable(): void
    {
        $schedule = new LondonSchedule();
        $this->assertSame('std:1:2026-12-28', $schedule->instanceKey(1, '2026-12-28', 'standard'));
    }
}
