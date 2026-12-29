<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Http;

final class FeedFetchException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
