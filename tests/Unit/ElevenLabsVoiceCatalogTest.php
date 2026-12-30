<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Application\ElevenLabsVoiceCatalog;
use PHPUnit\Framework\TestCase;

final class ElevenLabsVoiceCatalogTest extends TestCase
{
    public function testVoicesKeepNameCategoryAndLabels(): void
    {
        $voices = ElevenLabsVoiceCatalog::voicesFromBody((string) json_encode([
            'voices' => [
                ['voice_id' => 'vaPreviewVoice01', 'name' => 'Ann Preview', 'category' => 'premade', 'labels' => ['accent' => 'British', 'gender' => 'female', 'skip' => ['no']]],
                ['voice_id' => 'bad id', 'name' => 'Nope'],
                ['voice_id' => 'vaPreviewVoice01', 'name' => 'Duplicate'],
            ],
        ]));
        $this->assertCount(1, $voices);
        $this->assertSame('Ann Preview', $voices[0]['name']);
        $this->assertSame('premade', $voices[0]['category']);
        $this->assertSame('British', $voices[0]['labels']['accent']);
        $this->assertStringContainsString('premade', $voices[0]['detail']);
        $this->assertStringContainsString('British', $voices[0]['detail']);
        $this->assertArrayNotHasKey('skip', $voices[0]['labels']);
    }

    public function testPaginationUsesHasMoreAndNextPageToken(): void
    {
        $this->assertSame(['has_more' => true, 'next_page_token' => 'page-2'], ElevenLabsVoiceCatalog::pageState('{"has_more":true,"next_page_token":"page-2"}'));
        $this->assertSame(['has_more' => false, 'next_page_token' => null], ElevenLabsVoiceCatalog::pageState('{"has_more":true,"next_page_token":null}'));
        $this->assertSame('http://127.0.0.1:8098', ElevenLabsVoiceCatalog::originFromMock('http://127.0.0.1:8098/v1'));
    }
}
