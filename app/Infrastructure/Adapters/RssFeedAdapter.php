<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\SafeHttpClient;

final class RssFeedAdapter implements ProviderAdapter
{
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
            $response = $this->http->request('GET', $url, $headers);
            $status = $response['status'];
            $headersOut = $response['headers'];
            if ($status === 304) {
                return new AdapterResult(true, ['items' => [], 'not_modified' => true, 'etag' => $request['etag'] ?? null], ['http_status' => 304]);
            }
            if ($status >= 400) {
                return AdapterResult::blocked('feed_http_' . $status, 'Feed request failed.');
            }
            $xml = $response['body'];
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

    public function healthCheck(): AdapterResult
    {
        return new AdapterResult(true, ['parser' => 'ready']);
    }

    public function credentialsPresent(): bool
    {
        return true;
    }
}
