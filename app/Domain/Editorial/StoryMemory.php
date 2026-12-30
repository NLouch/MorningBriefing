<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Editorial;

/**
 * Matches candidate stories to previously covered ones by wording and event context,
 * and decides whether anything meaningful has changed.
 */
final class StoryMemory
{
    public const DAYS = 14;
    private const MATCH = 0.5;

    private const STOP = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'after', 'over', 'into', 'about', 'says', 'said', 'say', 'has', 'have', 'had',
        'will', 'would', 'could', 'should', 'been', 'being', 'are', 'was', 'were', 'its', 'his', 'her', 'their', 'they', 'them', 'who', 'what', 'when',
        'where', 'which', 'while', 'than', 'then', 'but', 'not', 'new', 'more', 'most', 'some', 'amid', 'ahead', 'out', 'off', 'how', 'why', 'you',
        'your', 'our', 'can', 'may', 'also', 'just', 'now', 'one', 'two', 'all', 'any', 'there', 'here', 'report', 'reports', 'reported', 'news',
        'update', 'latest', 'live', 'today', 'yesterday', 'week', 'day', 'year', 'people', 'officials', 'according', 'told', 'set', 'make', 'made',
        'get', 'gets', 'take', 'takes', 'took', 'part', 'other', 'such', 'only', 'very', 'these', 'those', 'because', 'before', 'during', 'under',
        'against', 'between', 'through', 'since', 'until', 'still', 'back', 'first', 'last', 'next', 'time', 'way', 'like', 'use', 'used'];

    private const DEVELOPMENTS = ['approve', 'reject', 'cancel', 'delay', 'postpone', 'confirm', 'sign', 'resign', 'charge', 'arrest', 'convict',
        'sentence', 'acquit', 'appeal', 'overturn', 'ban', 'lift', 'reopen', 'close', 'shut', 'suspend', 'resume', 'launch', 'recall', 'withdraw',
        'agree', 'settle', 'collapse', 'fail', 'pass', 'vote', 'elect', 'appoint', 'sack', 'fire', 'die', 'kill', 'injure', 'evacuat', 'rise',
        'rose', 'fall', 'fell', 'cut', 'increase', 'decrease', 'raise', 'halt', 'end', 'begin', 'start', 'complete', 'finish', 'release',
        'announce', 'unveil', 'block', 'rule', 'fine', 'sue', 'strike', 'merger', 'acquire', 'buy', 'sell', 'sold', 'win', 'won', 'lose', 'lost',
        'abandon', 'extend', 'expand', 'reverse', 'correct', 'retract', 'deny', 'admit', 'warn', 'order', 'found', 'find', 'miss', 'rescue', 'open'];

    /**
     * @param array{title:string,text:string,article_ids:list<int>,at:int,topics?:list<int>} $candidate
     * @param list<array<string,mixed>> $memory
     */
    public static function match(array $candidate, array $memory): ?array
    {
        $c = self::profile($candidate['title'], $candidate['text']);
        $best = null;
        $bestScore = 0.0;
        foreach ($memory as $m) {
            if (array_intersect($candidate['article_ids'], $m['article_ids']) !== []) {
                return $m + ['similarity' => 1.0];
            }
            $gap = abs($candidate['at'] - $m['at']) / 86400;
            if ($gap > self::DAYS) {
                continue;
            }
            $p = $m['profile'] ?? self::profile($m['title'], $m['text']);
            $score = self::similarity($c, $p);
            $shared = array_intersect($candidate['topics'] ?? [], $m['topics'] ?? []);
            if ($score > 0 && $shared !== []) {
                $score += 0.05;
            }
            if ($score > 0 && ($candidate['topics'] ?? []) !== [] && ($m['topics'] ?? []) !== [] && $shared === []) {
                $score -= 0.1;
            }
            $score -= min(0.1, $gap / 140);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $m;
            }
        }
        return $best !== null && $bestScore >= self::MATCH ? $best + ['similarity' => round(min(1.0, $bestScore), 2)] : null;
    }

    private static function similarity(array $a, array $b): float
    {
        $titles = array_intersect_key($a['title'], $b['title']);
        $all = array_intersect_key($a['all'], $b['all']);
        $entities = array_intersect_key($a['entities'], $b['entities']);
        if (count($all) < 2 || (count($titles) < 1 && count($entities) < 2)) {
            return 0.0;
        }
        $titleCover = count($titles) / max(1, min(count($a['title']), count($b['title'])));
        $allCover = count($all) / max(1, min(count($a['all']), count($b['all'])));
        $cross = max(
            count(array_intersect_key($a['title'], $b['all'])) / max(1, count($a['title'])),
            count(array_intersect_key($b['title'], $a['all'])) / max(1, count($b['title'])),
        );
        $entity = count($entities) === 0 ? 0.0 : count($entities) / max(1, min(count($a['entities']), count($b['entities'])));
        $score = 0.35 * $titleCover + 0.3 * $cross + 0.2 * $allCover + 0.15 * $entity;
        if (count($titles) < 2 && count($entities) < 2) {
            $score *= 0.7;
        }
        return $score;
    }

    /**
     * @param list<array<string,mixed>> $articles
     * @return array{classification:string,delta:string,fresh:list<int>}
     */
    public static function change(array $articles, array $m): array
    {
        $known = $m['profile'] ?? self::profile($m['title'], $m['text']);
        $knownNumbers = self::numbers($m['title'] . ' ' . $m['text']);
        $fresh = [];
        $delta = '';
        foreach ($articles as $a) {
            $id = (int) $a['id'];
            $at = strtotime((string) $a['published_at'] . ' UTC') ?: 0;
            if (in_array($id, $m['article_ids'], true) || $at <= $m['covered_until']) {
                continue;
            }
            $title = (string) $a['title'];
            $body = (string) ($a['allowed_excerpt'] ?? '');
            $p = self::profile($title, $body);
            $newTitle = array_diff_key($p['title'], $known['all']);
            $newAll = array_diff_key($p['all'], $known['all']);
            $numbers = array_diff(self::numbers($title . ' ' . $body), $knownNumbers);
            $developments = array_map(self::stem(...), self::DEVELOPMENTS);
            $development = array_filter(array_keys($newTitle), static fn ($w): bool => in_array($w, $developments, true));
            $share = count($newAll) / max(1, count($p['all']));
            $meaningful = $development !== []
                || ($numbers !== [] && count($newAll) >= 2)
                || (count($newTitle) >= 2 && count($newAll) >= 4 && $share >= 0.35);
            if ($meaningful) {
                $fresh[] = $id;
                $delta = $title;
            }
        }
        if ($fresh === []) {
            return ['classification' => 'unchanged', 'delta' => 'No meaningful change since it was last covered.', 'fresh' => []];
        }
        return ['classification' => 'update', 'delta' => 'New development: ' . $delta, 'fresh' => $fresh];
    }

    /** @return array{title:array<string,true>,all:array<string,true>,entities:array<string,true>} */
    public static function profile(string $title, string $text): array
    {
        $text = mb_substr(strip_tags($text), 0, 2000);
        return ['title' => self::tokens($title), 'all' => self::tokens($title . ' ' . $text), 'entities' => self::entities($title . '. ' . $text)];
    }

    /** @return list<string> */
    public static function entityList(string $text): array
    {
        return array_slice(array_map('strval', array_keys(self::entities($text))), 0, 20);
    }

    private static function tokens(string $text): array
    {
        $text = mb_strtolower((string) preg_replace("/['’]s\b/u", '', $text));
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [] as $w) {
            if (mb_strlen($w) < 3 || ctype_digit($w) || in_array($w, self::STOP, true)) {
                continue;
            }
            $out[self::stem($w)] = true;
        }
        return $out;
    }

    private static function stem(string $w): string
    {
        if (strlen($w) > 4) {
            if (str_ends_with($w, 'ies')) {
                $w = substr($w, 0, -3) . 'y';
            } elseif (str_ends_with($w, 'ing') && strlen($w) > 5) {
                $w = substr($w, 0, -3);
            } elseif (str_ends_with($w, 'ed') && strlen($w) > 4) {
                $w = substr($w, 0, -2);
            } elseif (preg_match('/(ches|shes|sses|xes)$/', $w) === 1) {
                $w = substr($w, 0, -2);
            } elseif (str_ends_with($w, 's') && !str_ends_with($w, 'ss') && !str_ends_with($w, 'us')) {
                $w = substr($w, 0, -1);
            }
        }
        if (strlen($w) > 4 && str_ends_with($w, 'e')) {
            $w = substr($w, 0, -1);
        }
        return $w;
    }

    private static function entities(string $text): array
    {
        $out = [];
        $words = [];
        foreach (preg_split('/(?<=[.!?:])\s+/u', $text) ?: [] as $sentence) {
            preg_match_all('/[\p{L}\p{N}]{3,}/u', $sentence, $m);
            $caps = array_filter($m[0], static fn (string $w): bool => preg_match('/^\p{Lu}/u', $w) === 1);
            if ($caps === [] || (count($m[0]) > 3 && count($caps) / count($m[0]) > 0.6)) {
                continue;
            }
            array_push($words, ...array_values($caps));
        }
        foreach ($words as $w) {
            $l = mb_strtolower($w);
            if (!in_array($l, self::STOP, true)) {
                $out[self::stem($l)] = true;
            }
        }
        return $out;
    }

    private static function numbers(string $text): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/', $text, $m);
        return array_values(array_unique(array_map(static fn (string $n): string => str_replace(',', '', $n), $m[0])));
    }
}
