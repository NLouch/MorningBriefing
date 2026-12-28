<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\SafeHttpClient;

final class TransloaditAssembler implements ProviderAdapter
{
    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly string $key,
        private readonly string $secret,
    ) {
    }

    public function identity(): string
    {
        return 'transloadit';
    }

    public function model(): string
    {
        return '';
    }

    public function validateConfig(): array
    {
        $errors = [];
        if ($this->key === '') {
            $errors[] = 'Transloadit key is missing.';
        }
        if ($this->secret === '') {
            $errors[] = 'Transloadit secret is missing.';
        }
        return $errors;
    }

    public function capabilities(): array
    {
        return [
            'async_assemblies' => true,
            'concat' => true,
            'assembly_verified' => false,
            'role' => 'fallback',
        ];
    }

    public function estimateCost(array $request): ?int
    {
        return null;
    }

    public function execute(array $request, string $idempotencyKey): AdapterResult
    {
        if ($this->key === '' || $this->secret === '') {
            return AdapterResult::blocked('credentials_missing', 'Transloadit credentials are not configured.');
        }
        return AdapterResult::blocked(
            'assembly_unverified',
            'Transloadit is the fallback assembler, but no live assembly job has been approved or run.'
        );
    }

    public function healthCheck(): AdapterResult
    {
        $errors = $this->validateConfig();
        return $errors === []
            ? new AdapterResult(true, ['configured' => true, 'live_called' => false])
            : AdapterResult::blocked('config_invalid', implode(' ', $errors));
    }

    public function credentialsPresent(): bool
    {
        return $this->key !== '' && $this->secret !== '';
    }
}
