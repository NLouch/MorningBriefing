<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

final class BraveSearchAdapter extends AbstractLiveAdapter
{
    public function identity(): string
    {
        return 'brave';
    }

    public function validateConfig(): array
    {
        return $this->credentialsPresent() ? [] : ['Brave Search API key is missing.'];
    }

    public function capabilities(): array
    {
        return ['web_search' => true, 'news_filter' => true, 'country' => 'GB'];
    }

    public function estimateCost(array $request): ?int
    {
        return null;
    }

    public function execute(array $request, string $idempotencyKey): AdapterResult
    {
        $blocked = $this->requireReady($request + ['paid' => true]);
        if ($blocked) {
            return $blocked;
        }
        $query = trim((string) ($request['query'] ?? ''));
        if ($query === '') {
            return AdapterResult::blocked('bad_request', 'Search query is empty.');
        }
        $params = http_build_query([
            'q' => $query,
            'country' => 'GB',
            'search_lang' => 'en',
            'ui_lang' => 'en-GB',
            'count' => min(20, (int) ($request['limit'] ?? 10)),
            'result_filter' => 'web,news',
        ]);
        $response = $this->http->request(
            'GET',
            'https://api.search.brave.com/res/v1/web/search?' . $params,
            [
                'Accept' => 'application/json',
                'X-Subscription-Token' => $this->apiKey,
            ],
            null,
            false
        );
        if ($response['status'] >= 400) {
            return AdapterResult::blocked('brave_http_' . $response['status'], 'Brave Search request failed.');
        }
        $json = json_decode($response['body'], true);
        if (!is_array($json)) {
            return AdapterResult::blocked('brave_schema', 'Brave Search returned invalid JSON.');
        }
        $items = [];
        foreach (($json['web']['results'] ?? []) as $row) {
            if (!is_array($row) || empty($row['url'])) {
                continue;
            }
            $items[] = [
                'title' => (string) ($row['title'] ?? ''),
                'url' => (string) $row['url'],
                'publisher' => (string) ($row['profile']['name'] ?? parse_url((string) $row['url'], PHP_URL_HOST) ?? ''),
                'date' => $row['age'] ?? $row['page_age'] ?? null,
                'snippet' => (string) ($row['description'] ?? ''),
            ];
        }
        return new AdapterResult(true, ['items' => $items, 'query_id' => $idempotencyKey], ['results' => count($items)]);
    }
}
