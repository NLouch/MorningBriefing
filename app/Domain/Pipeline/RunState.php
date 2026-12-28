<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Pipeline;

final class RunState
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const WAITING_RETRY = 'waiting_retry';
    public const AWAITING_APPROVAL = 'awaiting_approval';
    public const PAUSED_BUDGET = 'paused_budget';
    public const PAUSED_MANUAL = 'paused_manual';
    public const CANCELLING = 'cancelling';
    public const CANCELLED = 'cancelled';
    public const FAILED = 'failed';
    public const VALIDATING = 'validating';
    public const READY_TO_PUBLISH = 'ready_to_publish';
    public const PUBLISHED = 'published';

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        self::QUEUED => [self::RUNNING, self::CANCELLED, self::PAUSED_MANUAL],
        self::RUNNING => [self::WAITING_RETRY, self::AWAITING_APPROVAL, self::PAUSED_BUDGET, self::PAUSED_MANUAL, self::CANCELLING, self::FAILED, self::VALIDATING],
        self::WAITING_RETRY => [self::RUNNING, self::FAILED, self::CANCELLING],
        self::AWAITING_APPROVAL => [self::RUNNING, self::CANCELLING, self::PAUSED_MANUAL],
        self::PAUSED_BUDGET => [self::RUNNING, self::CANCELLING, self::FAILED],
        self::PAUSED_MANUAL => [self::RUNNING, self::CANCELLING, self::QUEUED],
        self::CANCELLING => [self::CANCELLED],
        self::VALIDATING => [self::READY_TO_PUBLISH, self::FAILED, self::AWAITING_APPROVAL],
        self::READY_TO_PUBLISH => [self::PUBLISHED, self::FAILED, self::CANCELLING],
        self::FAILED => [],
        self::CANCELLED => [],
        self::PUBLISHED => [],
    ];

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function assertTransition(string $from, string $to): void
    {
        if (!self::canTransition($from, $to)) {
            throw new \RuntimeException("Illegal run transition {$from} -> {$to}");
        }
    }
}
