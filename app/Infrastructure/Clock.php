<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

final class Clock
{
    public function __construct(private readonly ?\DateTimeImmutable $fixed = null)
    {
    }

    public function nowUtc(): \DateTimeImmutable
    {
        return $this->fixed ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function nowIn(string $timezone): \DateTimeImmutable
    {
        return $this->nowUtc()->setTimezone(new \DateTimeZone($timezone));
    }
}
