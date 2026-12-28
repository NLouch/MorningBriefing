<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

final class AdapterResult
{
    /** @param array<string, mixed> $data @param array<string, mixed> $usage */
    public function __construct(
        public readonly bool $ok,
        public readonly array $data,
        public readonly array $usage = [],
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly ?string $requestId = null,
    ) {
    }

    public static function blocked(string $code, string $message): self
    {
        return new self(false, [], [], $code, $message);
    }
}
