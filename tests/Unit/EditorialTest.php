<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Editorial\CanonicalUrl;
use MorningBrief\Domain\Editorial\Exclusions;
use MorningBrief\Domain\Editorial\Ranking;
use MorningBrief\Domain\Pipeline\RunState;
use MorningBrief\Domain\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;

final class EditorialTest extends TestCase
{
    public function testCanonicalUrlStripsTracking(): void
    {
        $canonical = new CanonicalUrl();
        $this->assertSame(
            'https://example.com/story?id=4',
            $canonical->normalise('https://Example.com/story?utm_source=x&id=4')
        );
    }

    public function testHardExclusionBlocksSpoilers(): void
    {
        $exclusions = new Exclusions();
        $result = $exclusions->evaluate('Weekend sports results round-up', [
            ['scope' => 'spoiler', 'pattern' => 'sports results', 'match_type' => 'phrase', 'enabled' => 1, 'reason' => 'spoiler'],
        ]);
        $this->assertTrue($result['blocked']);
    }

    public function testRankingBoundsFeedback(): void
    {
        $ranking = new Ranking();
        $score = $ranking->score(['topic' => 30, 'significance' => 25, 'novelty' => 20, 'evidence' => 15, 'geo' => 10, 'feedback' => 40]);
        $this->assertSame(10, $score['breakdown']['feedback']);
        $this->assertLessThanOrEqual(100, $score['score']);
    }

    public function testIllegalRunTransitionIsRejected(): void
    {
        $this->assertFalse(RunState::canTransition(RunState::PUBLISHED, RunState::RUNNING));
        $this->assertTrue(RunState::canTransition(RunState::QUEUED, RunState::RUNNING));
    }

    public function testSsrfBlocksLoopback(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SsrfGuard())->assertPublicHttpUrl('http://127.0.0.1/secret');
    }
}
