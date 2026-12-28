<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Pipeline;

final class Stages
{
    /** @var list<string> */
    public const ORDER = [
        'plan',
        'ingest',
        'discover',
        'select',
        'research',
        'script',
        'synthesise',
        'assemble',
        'artwork',
        'package',
        'validate',
        'publish',
        'notify',
    ];

    public static function next(?string $current): ?string
    {
        if ($current === null) {
            return self::ORDER[0];
        }
        $index = array_search($current, self::ORDER, true);
        if ($index === false) {
            return null;
        }
        return self::ORDER[$index + 1] ?? null;
    }
}
