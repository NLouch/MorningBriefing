<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Unit;

use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Security\SsrfGuard;
use MorningBrief\Infrastructure\Adapters\FeedParser;
use MorningBrief\Infrastructure\Adapters\RssFeedAdapter;
use MorningBrief\Infrastructure\Http\FeedFetchException;
use MorningBrief\Infrastructure\Http\SafeHttpClient;
use PHPUnit\Framework\TestCase;

final class LiveFeedSafetyTest extends TestCase
{
    /** @var list<array{url:string,headers:array<string,string>,ip:string}> */
    private array $calls = [];

    /** @param array<string, array{status:int,headers?:array<string,string>,body?:string}> $routes */
    private function client(array $routes, int $maxBytes = 100_000): SafeHttpClient
    {
        $guard = new SsrfGuard(static fn (string $host): array => match ($host) {
            'internal.example' => ['10.0.0.5'],
            default => ['93.184.216.34'],
        });
        return new SafeHttpClient($guard, 5, $maxBytes, function (string $url, array $headers, string $ip) use ($routes): array {
            $this->calls[] = ['url' => $url, 'headers' => $headers, 'ip' => $ip];
            return ($routes[$url] ?? ['status' => 404]) + ['headers' => [], 'body' => ''];
        });
    }

    private function rss(string $link = 'https://news.example/a'): string
    {
        return '<?xml version="1.0"?><rss version="2.0"><channel><title>T</title><language>en-gb</language>'
            . '<item><title>Council opens park</title><link>' . $link . '</link><description>Text</description>'
            . '<pubDate>Sun, 27 Dec 2026 08:00:00 GMT</pubDate></item></channel></rss>';
    }

    public function testFetchesThroughAPinnedAddressAndFollowsRedirects(): void
    {
        $client = $this->client([
            'https://one.example/feed' => ['status' => 301, 'headers' => ['location' => '/next']],
            'https://one.example/next' => ['status' => 302, 'headers' => ['location' => '//two.example/rss']],
            'https://two.example/rss' => ['status' => 200, 'body' => $this->rss('/story/1')],
        ]);
        $result = (new RssFeedAdapter($client))->execute(['url' => 'https://one.example/feed', 'etag' => '"x"'], 'k');
        $this->assertTrue($result->ok);
        $this->assertSame('https://two.example/story/1', $result->data['items'][0]['url']);
        $this->assertFalse($result->data['fixture']);
        $this->assertSame('93.184.216.34', $this->calls[0]['ip']);
        $this->assertArrayHasKey('If-None-Match', $this->calls[1]['headers']);
        $this->assertSame([], $this->calls[2]['headers']);
    }

    public function testRedirectToAPrivateAddressIsBlocked(): void
    {
        foreach (['http://127.0.0.1/admin', 'http://internal.example/x', 'http://169.254.169.254/latest', 'file:///etc/passwd', 'http://[::ffff:127.0.0.1]/'] as $target) {
            $this->calls = [];
            $client = $this->client(['https://one.example/feed' => ['status' => 302, 'headers' => ['location' => $target]]]);
            $result = (new RssFeedAdapter($client))->execute(['url' => 'https://one.example/feed'], 'k');
            $this->assertFalse($result->ok, $target);
            $this->assertSame('feed_blocked', $result->errorCode, $target);
            $this->assertCount(1, $this->calls);
        }
    }

    public function testRedirectLoopsAndOversizedFeedsFail(): void
    {
        $loop = $this->client(['https://one.example/feed' => ['status' => 302, 'headers' => ['location' => '/feed']]]);
        $this->assertSame('feed_too_many_redirects', (new RssFeedAdapter($loop))->execute(['url' => 'https://one.example/feed'], 'k')->errorCode);

        $big = $this->client(['https://one.example/feed' => ['status' => 200, 'body' => $this->rss()]], 50);
        $this->assertSame('feed_too_large', (new RssFeedAdapter($big))->execute(['url' => 'https://one.example/feed'], 'k')->errorCode);
    }

    public function testTimeoutsHttpErrorsAndNonFeedsAreReported(): void
    {
        $slow = new SafeHttpClient(new SsrfGuard(static fn (): array => ['93.184.216.34']), 5, 1000, static function (): array {
            throw new FeedFetchException('feed_timeout', 'The feed took too long to respond.');
        });
        $this->assertSame('feed_timeout', (new RssFeedAdapter($slow))->execute(['url' => 'https://one.example/feed'], 'k')->errorCode);

        $client = $this->client([
            'https://one.example/down' => ['status' => 503],
            'https://one.example/page' => ['status' => 200, 'body' => '<html><body>Hello</body></html>'],
            'https://one.example/junk' => ['status' => 200, 'body' => 'not xml'],
        ]);
        $adapter = new RssFeedAdapter($client);
        $this->assertSame('feed_http_503', $adapter->execute(['url' => 'https://one.example/down'], 'k')->errorCode);
        $this->assertSame('feed_invalid', $adapter->execute(['url' => 'https://one.example/page'], 'k')->errorCode);
        $this->assertSame('feed_invalid', $adapter->execute(['url' => 'https://one.example/junk'], 'k')->errorCode);
    }

    public function testUnsafeArticleLinksAreDropped(): void
    {
        $client = $this->client(['https://one.example/feed' => ['status' => 200, 'body' => $this->rss('javascript:alert(1)')]]);
        $result = (new RssFeedAdapter($client))->execute(['url' => 'https://one.example/feed'], 'k');
        $this->assertSame('', $result->data['items'][0]['url']);
    }

    public function testParserRejectsDtds(): void
    {
        $xml = '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&x;</title></item></channel></rss>';
        $this->expectException(\RuntimeException::class);
        (new FeedParser())->parse($xml, 10, true);
    }

    public function testParserReadsAtomAndNamespaces(): void
    {
        $atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom" xml:lang="en"><entry><id>1</id><title>Park</title>'
            . '<link rel="self" href="https://a.example/self"/><link rel="alternate" href="https://a.example/park"/>'
            . '<updated>2026-12-27T08:00:00Z</updated><author><name>Reporter</name></author><summary>Hi</summary></entry></feed>';
        $item = (new FeedParser())->parse($atom, 10, true)[0];
        $this->assertSame('https://a.example/park', $item['url']);
        $this->assertSame('Reporter', $item['author']);

        $rss = '<rss xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:atom="http://www.w3.org/2005/Atom"><channel><item><title>A</title>'
            . '<atom:link rel="self" href="https://a.example/self"/><link>https://a.example/a</link><dc:creator>Jo</dc:creator></item></channel></rss>';
        $item = (new FeedParser())->parse($rss, 10, true)[0];
        $this->assertSame('https://a.example/a', $item['url']);
        $this->assertSame('Jo', $item['author']);
    }

    public function testGuardBlocksReservedRangesAndCredentials(): void
    {
        $guard = new SsrfGuard(static fn (): array => ['93.184.216.34']);
        foreach (['100.64.0.1', '224.0.0.1', '0.0.0.0', '::ffff:10.0.0.1', '64:ff9b::7f00:1', 'ff02::1', 'fd00::1'] as $ip) {
            $this->assertTrue($guard->isBlockedIp($ip), $ip);
        }
        $this->assertFalse($guard->isBlockedIp('2a00:1450:4009:81f::200e'));
        $this->expectException(\InvalidArgumentException::class);
        $guard->assertPublicHttpUrl('https://user:pass@one.example/feed');
    }

    public function testFixtureHostsAreRecognised(): void
    {
        $this->assertTrue(FeedMode::isFixtureHost('https://news.example.test/rss.xml'));
        $this->assertFalse(FeedMode::isFixtureHost('https://feeds.bbci.co.uk/news/rss.xml'));
        $this->assertFalse(FeedMode::isFixtureHost('https://latest.example/rss'));
    }
}
