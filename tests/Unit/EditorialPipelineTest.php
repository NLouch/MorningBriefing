<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Editorial\ArticleWindow;
use MorningBrief\Domain\Editorial\Clustering;
use MorningBrief\Domain\Editorial\TopicMatcher;
use MorningBrief\Infrastructure\Adapters\FixtureFeedCatalog;
use MorningBrief\Infrastructure\Adapters\RssFeedAdapter;
use MorningBrief\Infrastructure\Http\SafeHttpClient;
use PHPUnit\Framework\TestCase;

final class EditorialPipelineTest extends TestCase
{
    public function testFirstRunWindowIsTwentyFourHoursBeforeCutoff(): void
    {
        $cutoff = new \DateTimeImmutable('2026-11-15 04:30:00', new \DateTimeZone('UTC'));
        $window = (new ArticleWindow())->resolve($cutoff, null, 24, 72);
        $this->assertSame('2026-11-14 04:30:00', $window['start']->format('Y-m-d H:i:s'));
        $inside = (new ArticleWindow())->classify('2026-11-14 09:00:00.000000', $window['start'], $window['cutoff'], new \DateTimeImmutable('2026-11-15 05:00:00', new \DateTimeZone('UTC')));
        $this->assertTrue($inside['accepted']);
        $stale = (new ArticleWindow())->classify('2026-11-07 08:00:00.000000', $window['start'], $window['cutoff'], new \DateTimeImmutable('2026-11-15 05:00:00', new \DateTimeZone('UTC')));
        $this->assertSame('outside_lookback', $stale['reason']);
        $late = (new ArticleWindow())->classify('2026-11-15 10:00:00.000000', $window['start'], $window['cutoff'], new \DateTimeImmutable('2026-11-15 12:00:00', new \DateTimeZone('UTC')));
        $this->assertSame('after_cutoff', $late['reason']);
        $unknown = (new ArticleWindow())->classify(null, $window['start'], $window['cutoff'], new \DateTimeImmutable('2026-11-15 05:00:00', new \DateTimeZone('UTC')));
        $this->assertTrue($unknown['date_unverified']);
    }

    public function testClusteringMergesSameTitleWithinEventGap(): void
    {
        $clusters = (new Clustering())->cluster([
            ['title' => 'Fixture rail timetable consultation opens', 'fingerprint' => 'a', 'published_at' => '2026-11-14 09:00:00'],
            ['title' => 'Fixture rail timetable consultation opens', 'fingerprint' => 'b', 'published_at' => '2026-11-14 09:30:00'],
            ['title' => 'Fixture council opens new library wing', 'fingerprint' => 'c', 'published_at' => '2026-11-14 08:00:00'],
        ]);
        $this->assertCount(2, $clusters);
        $this->assertCount(2, $clusters[0]['articles']);
    }

    public function testTopicMatcherUsesEnabledTopicsOnly(): void
    {
        $matcher = new TopicMatcher();
        $matches = $matcher->match('Fixture technology briefing on public AI registers', [
            ['id' => 1, 'slug' => 'technology', 'name' => 'Technology and AI', 'priority' => 'preferred', 'enabled' => 1],
            ['id' => 2, 'slug' => 'uk-headlines', 'name' => 'UK headlines', 'priority' => 'essential', 'enabled' => 0],
        ]);
        $this->assertNotSame([], $matches);
        $this->assertSame(1, $matches[0]['topic_id']);
        $this->assertSame(20, $matcher->topicPoints($matches));
    }

    public function testFixtureCatalogServesHostXmlWithoutNetwork(): void
    {
        $adapter = new RssFeedAdapter(
            new SafeHttpClient(),
            catalog: new FixtureFeedCatalog(dirname(__DIR__, 2) . '/resources/fixtures/feeds'),
        );
        $result = $adapter->execute(['url' => 'https://news.example.test/rss.xml'], 'fixture-test');
        $this->assertTrue($result->ok);
        $this->assertTrue($result->data['fixture']);
        $this->assertGreaterThanOrEqual(2, count($result->data['items']));
        $missing = $adapter->execute(['url' => 'https://missing.example.test/rss.xml'], 'fixture-missing');
        $this->assertFalse($missing->ok);
        $this->assertSame('fixture_missing', $missing->errorCode);
    }
}
