<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Infrastructure\Adapters\FeedParser;
use PHPUnit\Framework\TestCase;

final class FeedParserTest extends TestCase
{
    public function testParsesFixtureRssWithoutExternalEntities(): void
    {
        $xml = file_get_contents(dirname(__DIR__) . '/fixtures/sample-feed.xml');
        $items = (new FeedParser())->parse((string) $xml);
        $this->assertCount(2, $items);
        $this->assertSame('Fixture council opens new library wing', $items[0]['title']);
        $this->assertStringContainsString('https://news.example.test/library', $items[0]['url']);
    }
}
