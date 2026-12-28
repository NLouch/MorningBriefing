<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

final class SmtpNotifier implements ProviderAdapter
{
    /** @param array{host:string,port:int,username:string,password:string,from:string,to:string} $smtp */
    public function __construct(private readonly array $smtp)
    {
    }

    public function identity(): string
    {
        return 'smtp';
    }

    public function model(): string
    {
        return '';
    }

    public function validateConfig(): array
    {
        $errors = [];
        if (($this->smtp['host'] ?? '') === '') {
            $errors[] = 'SMTP host is missing.';
        }
        if (($this->smtp['to'] ?? '') === '') {
            $errors[] = 'Notification recipient is not configured.';
        }
        return $errors;
    }

    public function capabilities(): array
    {
        return ['email' => true];
    }

    public function estimateCost(array $request): ?int
    {
        return 0;
    }

    public function execute(array $request, string $idempotencyKey): AdapterResult
    {
        $errors = $this->validateConfig();
        if ($errors !== []) {
            return AdapterResult::blocked('smtp_unconfigured', implode(' ', $errors));
        }
        return AdapterResult::blocked('smtp_not_sent', 'Notification sending waits until SMTP is confirmed in setup. Publication is independent of mail.');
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
        return ($this->smtp['host'] ?? '') !== '' && ($this->smtp['to'] ?? '') !== '';
    }
}
