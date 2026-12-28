<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\SafeHttpClient;

final class MetOfficeAdapter extends AbstractLiveAdapter
{
    public function __construct(
        SafeHttpClient $http,
        string $apiKey,
        private readonly string $latitude,
        private readonly string $longitude,
    ) {
        parent::__construct($http, $apiKey, '');
    }

    public function identity(): string
    {
        return 'metoffice';
    }

    public function validateConfig(): array
    {
        $errors = [];
        if (!$this->credentialsPresent()) {
            $errors[] = 'Met Office API key is missing.';
        }
        if ($this->latitude === '' || $this->longitude === '') {
            $errors[] = 'Weather coordinates are not configured. Local area stays empty until setup.';
        }
        return $errors;
    }

    public function capabilities(): array
    {
        return ['site_specific' => true, 'attribution' => 'Met Office'];
    }

    public function estimateCost(array $request): ?int
    {
        return 0;
    }

    public function execute(array $request, string $idempotencyKey): AdapterResult
    {
        $errors = $this->validateConfig();
        if ($errors !== []) {
            return AdapterResult::blocked('config_invalid', implode(' ', $errors));
        }
        $lat = rawurlencode($this->latitude);
        $lon = rawurlencode($this->longitude);
        $url = "https://data.hub.api.metoffice.gov.uk/sitespecific/v0/point/daily?latitude={$lat}&longitude={$lon}";
        $response = $this->http->request('GET', $url, [
            'Accept' => 'application/json',
            'apikey' => $this->apiKey,
        ], null, false);
        if ($response['status'] >= 400) {
            return AdapterResult::blocked('metoffice_http_' . $response['status'], 'Met Office request failed.');
        }
        $json = json_decode($response['body'], true);
        if (!is_array($json)) {
            return AdapterResult::blocked('metoffice_schema', 'Met Office returned invalid JSON.');
        }
        return new AdapterResult(true, [
            'forecast' => $json,
            'attribution' => 'Met Office',
            'source' => 'https://www.metoffice.gov.uk/',
            'retrieved_at' => gmdate('c'),
        ]);
    }
}
