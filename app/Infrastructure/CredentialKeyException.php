<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

/** A credential key failure whose reason is safe to print. */
final class CredentialKeyException extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
