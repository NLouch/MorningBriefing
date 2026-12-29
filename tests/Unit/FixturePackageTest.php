<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Package\FixturePackage;
use PHPUnit\Framework\TestCase;

final class FixturePackageTest extends TestCase
{
    public function testTimesLinesAndChaptersFromClipsAndGaps(): void
    {
        $timeline = FixturePackage::timeline($this->lines(), [
            ['chapter_id' => 'intro', 'title' => 'Opening', 'story_id' => null],
            ['chapter_id' => 'empty', 'title' => 'Unused'],
            ['chapter_id' => 'story-1', 'title' => 'Fixture story', 'story_id' => 'abc'],
        ], 4300);

        $this->assertSame(350, $timeline['gap_ms']);
        $this->assertSame([0, 1550, 3100], array_column($timeline['lines'], 'start_ms'));
        $this->assertSame([1200, 2750, 4300], array_column($timeline['lines'], 'end_ms'));
        $this->assertSame(['intro', 'story-1'], array_column($timeline['chapters'], 'chapter_id'));
        $this->assertSame([0, 3100], array_column($timeline['chapters'], 'start_ms'));
        $this->assertSame([3100, 4300], array_column($timeline['chapters'], 'end_ms'));
    }

    public function testOmitsChaptersWhenTheScriptHasNone(): void
    {
        $timeline = FixturePackage::timeline([$this->lines()[0]], [], 1200);
        $this->assertSame([], $timeline['chapters']);
        $this->assertSame(0, $timeline['gap_ms']);
        $this->assertSame(1200, $timeline['lines'][0]['end_ms']);
    }

    public function testRejectsAudioShorterThanItsClips(): void
    {
        $this->expectException(\RuntimeException::class);
        FixturePackage::timeline($this->lines(), [], 2000);
    }

    public function testTranscriptIsLabelledAndRepeatsStoredLines(): void
    {
        $timeline = FixturePackage::timeline($this->lines(), [], 4300);
        $text = FixturePackage::transcript($timeline['lines'], '2026-12-29');
        $this->assertStringStartsWith('FIXTURE TEST MATERIAL - not for publication', $text);
        $this->assertStringContainsString("[00:00.0] Presenter A: First line\n[00:01.5] Presenter B: Second line\n[00:03.1] Presenter A: Third line\n", $text);
        $this->assertSame('01:05.2', FixturePackage::clock(65250));
    }

    /** @return list<array{segment_id:string,chapter_id:string,speaker_id:string,text:string,claim_ids:list<string>,duration_ms:int}> */
    private function lines(): array
    {
        $line = static fn (string $id, string $chapter, string $speaker, string $text): array => [
            'segment_id' => $id, 'chapter_id' => $chapter, 'speaker_id' => $speaker, 'text' => $text, 'claim_ids' => [], 'duration_ms' => 1200,
        ];
        return [
            $line('intro-1', 'intro', 'A', 'First line'),
            $line('intro-2', 'intro', 'B', 'Second line'),
            $line('story-1-1', 'story-1', 'A', 'Third line'),
        ];
    }
}
