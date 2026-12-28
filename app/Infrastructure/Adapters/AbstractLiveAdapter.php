<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\SafeHttpClient;

abstract class AbstractLiveAdapter implements ProviderAdapter
{
    public function __construct(
        protected readonly SafeHttpClient $http,
        protected readonly string $apiKey,
        protected readonly string $modelId = '',
    ) {
    }

    public function model(): string
    {
        return $this->modelId;
    }

    public function credentialsPresent(): bool
    {
        return $this->apiKey !== '';
    }

    public function healthCheck(): AdapterResult
    {
        $errors = $this->validateConfig();
        if ($errors !== []) {
            return AdapterResult::blocked('config_invalid', implode(' ', $errors));
        }
        return new AdapterResult(true, ['configured' => true, 'live_called' => false]);
    }

    protected function requireReady(array $request, bool $needsModel = false): ?AdapterResult
    {
        if (!empty($request['paid']) && empty($request['allow_paid'])) {
            return AdapterResult::blocked('paid_blocked', 'Paid provider calls stay blocked until setup, budget and an explicit confirmation.');
        }
        if (!$this->credentialsPresent()) {
            return AdapterResult::blocked('credentials_missing', 'Provider credentials are not configured.');
        }
        if ($needsModel && $this->modelId === '') {
            return AdapterResult::blocked('model_missing', 'No model ID is configured. Choose a model during setup.');
        }
        return null;
    }
}
