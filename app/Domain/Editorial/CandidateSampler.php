<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Editorial;

/** Picks a bounded, time-spread set of candidate articles from a lookback window. */
final class CandidateSampler
{
    public const BASE = 150;
    public const MAX = 300;
    private const BUCKET_HOURS = 6;

    public static function cap(float $hours): int
    {
        $extraDays = max(0, (int) ceil($hours / 24) - 1);
        return min(self::MAX, self::BASE + 50 * $extraDays);
    }

    /**
     * Takes articles in turn from each six-hour slice of the window and each source inside it.
     *
     * @param list<array<string, mixed>> $articles
     * @return list<array<string, mixed>>
     */
    public static function sample(array $articles, \DateTimeImmutable $start, \DateTimeImmutable $cutoff): array
    {
        $from = $start->getTimestamp();
        $span = max(1, $cutoff->getTimestamp() - $from);
        $cap = self::cap($span / 3600);
        if (count($articles) <= $cap) {
            return $articles;
        }
        $buckets = [];
        foreach ($articles as $a) {
            $at = strtotime((string) $a['published_at'] . ' UTC') ?: $from;
            $b = intdiv(max(0, min($span - 1, $at - $from)), self::BUCKET_HOURS * 3600);
            $buckets[$b][(int) ($a['source_id'] ?? 0)][] = $a;
        }
        krsort($buckets);
        $queues = [];
        foreach ($buckets as $sources) {
            foreach ($sources as &$list) {
                $list = array_reverse($list);
            }
            unset($list);
            $queues[] = self::interleave(array_values($sources));
        }
        $picked = array_slice(self::interleave($queues), 0, $cap);
        usort($picked, static fn (array $x, array $y): int => [$x['published_at'], (int) $x['id']] <=> [$y['published_at'], (int) $y['id']]);
        return $picked;
    }

    private static function interleave(array $lists): array
    {
        $out = [];
        $longest = max(array_map('count', $lists));
        for ($i = 0; $i < $longest; $i++) {
            foreach ($lists as $list) {
                if (isset($list[$i])) {
                    $out[] = $list[$i];
                }
            }
        }
        return $out;
    }
}
