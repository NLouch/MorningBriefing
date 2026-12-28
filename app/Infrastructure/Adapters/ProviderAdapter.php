<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

interface ProviderAdapter
{
    public function identity(): string;

    public function model(): string;

    /** @return list<string> */
    public function validateConfig(): array;

    /** @return array<string, mixed> */
    public function capabilities(): array;

    /** @param array<string, mixed> $request */
    public function estimateCost(array $request): ?int;

    /** @param array<string, mixed> $request */
    public function execute(array $request, string $idempotencyKey): AdapterResult;

    public function healthCheck(): AdapterResult;

    public function credentialsPresent(): bool;
}
