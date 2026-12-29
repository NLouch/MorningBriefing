<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Pipeline;

/** Which kind of news a run reads. Recorded on the run when it is queued. */
final class FeedMode
{
    public const FIXTURE = 'fixture';
    public const STANDARD = 'standard';
    public const LIVE_FEEDS = 'live_feeds';

    /** Stages a live-feed run may execute. */
    public const LIVE_FEED_STAGES = ['plan', 'ingest', 'discover', 'select'];

    public static function isLiveFeeds(array $row): bool
    {
        return ($row['feed_mode'] ?? null) === self::LIVE_FEEDS;
    }

    /** Hosts under the reserved .test domain and the example.test fixture feeds are synthetic. */
    public static function isFixtureHost(string $hostOrUrl): bool
    {
        $host = str_contains($hostOrUrl, '://') ? (string) parse_url($hostOrUrl, PHP_URL_HOST) : $hostOrUrl;
        $host = strtolower(rtrim($host, '.'));
        return $host === 'test' || str_ends_with($host, '.test');
    }

    public static function label(?string $mode): string
    {
        return match ($mode) {
            self::LIVE_FEEDS => 'Live feeds',
            self::STANDARD => 'Standard',
            default => 'Fixture',
        };
    }
}
