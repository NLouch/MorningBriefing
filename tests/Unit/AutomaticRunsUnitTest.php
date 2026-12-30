<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Editorial\CandidateSampler;
use MorningBrief\Domain\Editorial\StoryMemory;
use MorningBrief\Domain\Schedule\Recurrence;
use MorningBrief\Infrastructure\Adapters\CloudConvertMastering;
use MorningBrief\Infrastructure\Adapters\SmtpMailer;
use PHPUnit\Framework\TestCase;

final class AutomaticRunsUnitTest extends TestCase
{
    private function sched(array $over = []): array
    {
        return $over + ['repeat_kind' => 'weekly', 'weekdays' => 'sun', 'one_off_date' => null, 'start_local' => '04:30', 'cutoff_local' => '04:30', 'ready_local' => '07:00'];
    }

    public function testOccurrencesFollowBritishSummerTime(): void
    {
        $r = new Recurrence();
        $this->assertSame('04:30', $r->occurrence($this->sched(), '2026-03-22')['start']->format('H:i'));
        $this->assertSame('03:30', $r->occurrence($this->sched(), '2026-03-29')['start']->format('H:i'));
        $gap = $r->occurrence($this->sched(['start_local' => '01:30']), '2026-03-29');
        $this->assertSame('01:00', $gap['start']->format('H:i'));
        $twice = $r->occurrence($this->sched(['start_local' => '01:30']), '2026-10-25');
        $this->assertSame('00:30', $twice['start']->format('H:i'));
        $this->assertTrue(Recurrence::occursOn($this->sched(), '2026-10-25'));
        $this->assertFalse(Recurrence::occursOn($this->sched(), '2026-10-26'));
        $this->assertTrue(Recurrence::overlap($this->sched(), $this->sched(['repeat_kind' => 'once', 'one_off_date' => '2026-10-25', 'start_local' => '06:00', 'cutoff_local' => '06:00', 'ready_local' => '08:00'])));
        $this->assertFalse(Recurrence::overlap($this->sched(), $this->sched(['start_local' => '07:00', 'cutoff_local' => '07:00', 'ready_local' => '09:00'])));
    }

    public function testCandidatesSpreadAcrossLongWindows(): void
    {
        $start = new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('UTC'));
        $articles = [];
        for ($i = 0; $i < 720; $i++) {
            $articles[] = ['id' => $i, 'source_id' => $i % 3, 'published_at' => $start->modify('+' . ($i * 6) . ' minutes')->format('Y-m-d H:i:s')];
        }
        $picked = CandidateSampler::sample($articles, $start, $start->modify('+72 hours'));
        $this->assertCount(250, $picked);
        $days = array_count_values(array_map(static fn (array $a): string => substr($a['published_at'], 0, 10), $picked));
        $this->assertCount(3, $days);
        $this->assertGreaterThan(70, min($days));
        $this->assertSame(150, CandidateSampler::cap(24));
        $this->assertSame(300, CandidateSampler::cap(168));
    }

    public function testStoryMemory(): void
    {
        $at = strtotime('2026-12-01 05:00:00 UTC');
        $memory = [[
            'title' => 'Thames Water announces hosepipe ban for London',
            'text' => 'Thames Water will introduce a hosepipe ban across London from Monday after a dry autumn.',
            'article_ids' => [1], 'at' => $at, 'covered_until' => $at - 3600, 'topics' => [1],
        ]];
        $candidate = static fn (string $t, string $x, int $id = 2): array => ['title' => $t, 'text' => $t . '. ' . $x, 'article_ids' => [$id], 'at' => $at + 86400, 'topics' => [1]];
        $same = $candidate('London faces Thames Water hosepipe ban', 'A hosepipe ban from Thames Water begins on Monday across London.');
        $hit = StoryMemory::match($same, $memory);
        $this->assertNotNull($hit);
        $this->assertNull(StoryMemory::match($candidate('London marathon route changed', 'Runners will cross Tower Bridge twice this spring.'), $memory));
        $this->assertSame('unchanged', StoryMemory::change([['id' => 1, 'title' => 'x', 'allowed_excerpt' => '', 'published_at' => '2026-12-02 00:00:00']], $hit)['classification']);
        $this->assertSame('unchanged', StoryMemory::change([['id' => 2, 'title' => 'London faces Thames Water hosepipe ban', 'allowed_excerpt' => 'A hosepipe ban from Thames Water begins on Monday across London.', 'published_at' => '2026-12-02 00:00:00']], $hit)['classification']);
        $update = StoryMemory::change([['id' => 3, 'title' => 'Thames Water lifts London hosepipe ban', 'allowed_excerpt' => 'Heavy rain refilled reservoirs and Thames Water ended the restrictions.', 'published_at' => '2026-12-02 00:00:00']], $hit);
        $this->assertSame('update', $update['classification']);
        $this->assertNotNull(StoryMemory::match($candidate('Thames Water lifts London hosepipe ban', 'Heavy rain refilled reservoirs and Thames Water ended the restrictions.', 3), $memory));
    }

    public function testCloudConvertErrorsAreSanitised(): void
    {
        $key = 'secret-cloud-key-value';
        $msg = CloudConvertMastering::errorMessage(403, ['code' => 'FORBIDDEN', 'message' => 'Account suspended. Bearer abcdefghijklmnop https://x.test/?sig=1 ' . $key], $key);
        $this->assertStringContainsString('FORBIDDEN: Account suspended', $msg);
        $this->assertStringNotContainsString($key, $msg);
        $this->assertStringNotContainsString('abcdefghijklmnop', $msg);
        $this->assertStringNotContainsString('x.test', $msg);
        $this->assertStringContainsString('without giving a reason', CloudConvertMastering::errorMessage(403));
        $this->assertSame('INVALID_DATA: Bad input', CloudConvertMastering::jobError(['tasks' => [['status' => 'error', 'code' => 'INVALID_DATA', 'message' => 'Bad input']]]));
    }

    public function testMailHeadersCannotBeInjected(): void
    {
        $m = SmtpMailer::message('a@example.com', 'b@example.com', "Hi\r\nBcc: c@example.com", 'Body');
        $this->assertStringNotContainsString("\r\nBcc:", $m);
        $this->assertFalse((new SmtpMailer(transport: static fn (): string => 'ok'))->send(['host' => 'x', 'port' => 25, 'username' => 'u', 'from' => 'a@example.com', 'to' => 'b@example.com'], 'p', 's', 'b')['ok']);
    }
}
