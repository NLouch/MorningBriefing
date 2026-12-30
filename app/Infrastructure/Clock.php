<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

final class Clock
{
    public function __construct(private ?\DateTimeImmutable $fixed = null)
    {
    }

    /** Moves a fixed clock forward in tests. */
    public function set(\DateTimeImmutable $at): void
    {
        $this->fixed = $at->setTimezone(new \DateTimeZone('UTC'));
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
