<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\SchedulerService;
use MorningBrief\Infrastructure\Clock;
use PHPUnit\Framework\TestCase;

final class SchedulerIgnoreTimeTest extends TestCase
{
    public function testEarlyTickCreatesTodaysEditionBeforeTheStartTime(): void
    {
        $app = mb_boot();
        try {
            $schedule = $app->settings->schedule();
            $this->assertNotNull($schedule);
            $scheduler = new SchedulerService(
                $app->db,
                $app->settings,
                new Clock(new \DateTimeImmutable('2026-12-20 02:00:00', new \DateTimeZone('UTC'))),
            );

            $this->assertSame([], $scheduler->tick());
            $created = $scheduler->tickIgnoringTime();
            $this->assertCount(1, $created);
            $this->assertSame('std:' . $schedule['id'] . ':2026-12-20', $created[0]['instance_key']);
            $again = $scheduler->tickIgnoringTime();
            $this->assertCount(1, $again);
            $this->assertSame('spc:' . $schedule['id'] . ':2026-12-20:ignore-time', $again[0]['instance_key']);
            $this->assertSame([], $scheduler->tickIgnoringTime());
        } finally {
            mb_close_db($app->db);
        }
    }

    public function testEarlyTickAddsOneSeparateEditionWhenTodayAlreadyExists(): void
    {
        $app = mb_boot();
        try {
            $schedule = $app->settings->schedule();
            $this->assertNotNull($schedule);
            $scheduler = new SchedulerService(
                $app->db,
                $app->settings,
                new Clock(new \DateTimeImmutable('2026-12-21 02:00:00', new \DateTimeZone('UTC'))),
            );
            $this->assertNotNull($scheduler->enqueueStandard((int) $schedule['id'], '2026-12-21', $schedule, 'review'));

            $created = $scheduler->tickIgnoringTime();
            $this->assertCount(1, $created);
            $this->assertSame('spc:' . $schedule['id'] . ':2026-12-21:ignore-time', $created[0]['instance_key']);
            $this->assertSame([], $scheduler->tickIgnoringTime());
        } finally {
            mb_close_db($app->db);
        }
    }

    public function testManualReviewCreatesAnotherRunWhenTodayAlreadyExists(): void
    {
        $app = mb_boot();
        try {
            $schedule = $app->settings->schedule();
            $this->assertNotNull($schedule);
            $first = $app->scheduler->enqueueStandard((int) $schedule['id'], '2026-12-22', $schedule, 'run');
            $this->assertNotNull($first);
            $review = $app->scheduler->enqueueManualReview((int) $schedule['id'], '2026-12-22', $schedule);
            $again = $app->scheduler->enqueueManualReview((int) $schedule['id'], '2026-12-22', $schedule);
            $this->assertNotSame($first['public_id'], $review['public_id']);
            $this->assertNotSame($review['public_id'], $again['public_id']);
            $this->assertStringStartsWith('spc:' . $schedule['id'] . ':2026-12-22:review-', $review['instance_key']);
            $standard = (int) $app->db->pdo()->query("SELECT COUNT(*) FROM editions WHERE instance_key = 'std:" . (int) $schedule['id'] . ":2026-12-22'")->fetchColumn();
            $this->assertSame(1, $standard);
        } finally {
            mb_close_db($app->db);
        }
    }
}
