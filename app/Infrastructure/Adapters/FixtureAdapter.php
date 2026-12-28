<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

final class FixtureAdapter implements ProviderAdapter
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        private readonly string $id,
        private readonly array $payload = [],
    ) {
    }

    public function identity(): string
    {
        return 'fixture:' . $this->id;
    }

    public function model(): string
    {
        return 'fixture';
    }

    public function validateConfig(): array
    {
        return [];
    }

    public function capabilities(): array
    {
        return ['fixture' => true, 'publish_production' => false];
    }

    public function estimateCost(array $request): ?int
    {
        return 0;
    }

    public function execute(array $request, string $idempotencyKey): AdapterResult
    {
        return new AdapterResult(true, $this->payload + ['fixture' => true, 'request' => $request], ['cost_micros' => 0], null, null, $idempotencyKey);
    }

    public function healthCheck(): AdapterResult
    {
        return new AdapterResult(true, ['fixture' => true]);
    }

    public function credentialsPresent(): bool
    {
        return true;
    }
}
