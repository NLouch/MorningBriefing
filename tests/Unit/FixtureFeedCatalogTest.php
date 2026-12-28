<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Infrastructure\Adapters\FeedParser;
use MorningBrief\Infrastructure\Adapters\FixtureFeedCatalog;
use PHPUnit\Framework\TestCase;

final class FixtureFeedCatalogTest extends TestCase
{
    public function testFixtureDatesFollowTheEditionCutoff(): void
    {
        $catalog = new FixtureFeedCatalog(dirname(__DIR__, 2) . '/resources/fixtures/feeds');
        $anchor = new \DateTimeImmutable('2026-12-28 04:30:00', new \DateTimeZone('UTC'));
        $xml = $catalog->xmlFor('https://news.example.test/rss.xml', $anchor);
        $this->assertNotNull($xml);
        $items = (new FeedParser())->parse($xml);
        $byUrl = [];
        foreach ($items as $item) {
            $byUrl[$item['url']] = $item['published_at'];
        }
        $this->assertSame('2026-12-28 00:30:00.000000', $byUrl['https://news.example.test/library']);
        $this->assertSame('2026-12-20 04:30:00.000000', $byUrl['https://news.example.test/stale']);
        $this->assertSame('2026-12-28 06:30:00.000000', $byUrl['https://news.example.test/after-cutoff']);
        $this->assertNull($byUrl['https://news.example.test/undated']);
    }
}
