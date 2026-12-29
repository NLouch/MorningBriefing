<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\FeedFetchException;
use MorningBrief\Infrastructure\Http\SafeHttpClient;

final class RssFeedAdapter implements ProviderAdapter
{
    public const MAX_LIVE_ITEMS = 60;
    public const DEFAULT_TIMEOUT = 6.0;

    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly FeedParser $parser = new FeedParser(),
        private readonly ?string $fixtureXml = null,
        private readonly ?FixtureFeedCatalog $catalog = null,
    ) {
    }

    public function identity(): string
    {
        return 'rss';
    }

    public function model(): string
    {
        return '';
    }

    public function validateConfig(): array
    {
        return [];
    }

    public function capabilities(): array
    {
        return ['conditional_get' => true, 'atom' => true, 'rss' => true];
    }

    public function estimateCost(array $request): ?int
    {
        return 0;
    }

    public function execute(array $request, string $idempotencyKey): AdapterResult
    {
        $xml = $this->fixtureXml;
        $status = 200;
        $headersOut = [];
        $fixture = $xml !== null;
        if ($xml === null && $this->catalog !== null) {
            $anchor = null;
            if (!empty($request['fixture_anchor']) && is_string($request['fixture_anchor'])) {
                try {
                    $anchor = new \DateTimeImmutable($request['fixture_anchor'], new \DateTimeZone('UTC'));
                } catch (\Throwable) {
                    $anchor = null;
                }
            }
            $xml = $this->catalog->xmlFor((string) ($request['url'] ?? ''), $anchor);
            $fixture = true;
            if ($xml === null) {
                return AdapterResult::blocked('fixture_missing', 'No fixture feed is registered for this source. Live fetch is skipped in fixture mode.');
            }
        }
        if ($xml === null) {
            $url = (string) ($request['url'] ?? '');
            $headers = [];
            if (!empty($request['etag'])) {
                $headers['If-None-Match'] = (string) $request['etag'];
            }
            if (!empty($request['last_modified'])) {
                $headers['If-Modified-Since'] = (string) $request['last_modified'];
            }
            $timeout = isset($request['timeout']) ? (float) $request['timeout'] : self::DEFAULT_TIMEOUT;
            try {
                $response = $this->http->fetchFeed($url, $headers, $timeout);
            } catch (FeedFetchException $e) {
                return AdapterResult::blocked($e->errorCode, $e->getMessage());
            } catch (\InvalidArgumentException $e) {
                return AdapterResult::blocked('feed_blocked', 'This feed address cannot be fetched. ' . $e->getMessage());
            }
            $status = $response['status'];
            $headersOut = $response['headers'];
            if ($status === 304) {
                return new AdapterResult(true, ['items' => [], 'not_modified' => true, 'etag' => $request['etag'] ?? null, 'status' => 304], ['http_status' => 304]);
            }
            if ($status < 200 || $status >= 300) {
                return new AdapterResult(false, ['status' => $status], [], 'feed_http_' . $status, 'The feed server answered with HTTP ' . $status . '.');
            }
            try {
                $items = $this->parser->parse($response['body'], self::MAX_LIVE_ITEMS, true);
            } catch (\Throwable $e) {
                return new AdapterResult(false, ['status' => $status], [], 'feed_invalid', $e->getMessage() . ' Check that the address is an RSS or Atom feed.');
            }
            foreach ($items as &$item) {
                $item['url'] = $this->absoluteLink($response['url'], $item['url']);
            }
            unset($item);
            return new AdapterResult(true, [
                'items' => $items,
                'etag' => isset($headersOut['etag']) ? mb_substr($headersOut['etag'], 0, 255) : null,
                'last_modified' => isset($headersOut['last-modified']) ? mb_substr($headersOut['last-modified'], 0, 80) : null,
                'status' => $status,
                'fixture' => false,
            ], ['item_count' => count($items)]);
        }
        $items = $this->parser->parse($xml);
        return new AdapterResult(true, [
            'items' => $items,
            'etag' => $headersOut['etag'] ?? null,
            'last_modified' => $headersOut['last-modified'] ?? null,
            'status' => $status,
            'fixture' => $fixture,
        ], ['item_count' => count($items)]);
    }

    private function absoluteLink(string $base, string $link): string
    {
        $link = trim($link);
        if ($link === '') {
            return '';
        }
        $parts = parse_url($base);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($link, '//')) {
            $link = $parts['scheme'] . ':' . $link;
        } elseif (str_starts_with($link, '/')) {
            $link = $origin . $link;
        } elseif (preg_match('#^[a-z][a-z0-9+.-]*:#i', $link) !== 1) {
            $path = (string) ($parts['path'] ?? '/');
            $link = $origin . (substr($path, 0, (int) strrpos($path, '/') + 1) ?: '/') . $link;
        }
        $linkParts = parse_url($link);
        $scheme = strtolower((string) ($linkParts['scheme'] ?? ''));
        if (($scheme !== 'http' && $scheme !== 'https') || empty($linkParts['host']) || isset($linkParts['user'])) {
            return '';
        }
        $link = str_replace(' ', '%20', $link);
        return strlen($link) > 1000 ? '' : $link;
    }

    public function healthCheck(): AdapterResult
    {
        return new AdapterResult(true, ['parser' => 'ready']);
    }

    public function credentialsPresent(): bool
    {
        return true;
    }
}
