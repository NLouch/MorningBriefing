<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\SafeHttpClient;

final class CloudConvertAssembler extends AbstractLiveAdapter
{
    public function __construct(SafeHttpClient $http, string $apiKey, private readonly string $region = 'eu-central')
    {
        parent::__construct($http, $apiKey, '');
    }

    public function identity(): string
    {
        return 'cloudconvert';
    }

    public function validateConfig(): array
    {
        return $this->credentialsPresent() ? [] : ['CloudConvert API key is missing.'];
    }

    public function capabilities(): array
    {
        return [
            'async_jobs' => true,
            'ffmpeg_command' => true,
            'assembly_verified' => false,
            'note' => 'Assembly is not claimed until a real test job succeeds.',
        ];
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
        return AdapterResult::blocked(
            'assembly_unverified',
            'CloudConvert is the primary assembler, but no live assembly job has been approved or run. Publication stays blocked.'
        );
    }

    public function endpoint(): string
    {
        return match ($this->region) {
            'eu-central' => 'https://eu-central.api.cloudconvert.com/v2',
            'us-east' => 'https://us-east.api.cloudconvert.com/v2',
            default => 'https://api.cloudconvert.com/v2',
        };
    }
}
