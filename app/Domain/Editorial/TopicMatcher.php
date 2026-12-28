<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Editorial;

final class TopicMatcher
{
    /** @var array<string, list<string>> */
    private const ALIASES = [
        'uk-headlines' => ['uk', 'britain', 'british', 'westminster', 'england', 'scotland', 'wales', 'london', 'council'],
        'international' => ['international', 'global', 'world'],
        'politics' => ['politics', 'policy', 'westminster', 'parliament', 'government'],
        'business' => ['business', 'economy', 'market', 'markets'],
        'technology' => ['technology', 'artificial intelligence', 'ai'],
        'legal-tech' => ['legal', 'law', 'solicitor'],
        'smart-home' => ['home assistant', 'smart home'],
        'entertainment' => ['entertainment', 'film', 'television'],
        'local-weather' => ['weather', 'forecast', 'local'],
    ];

    /**
     * @param list<array<string, mixed>> $topics
     * @return list<array{topic_id:int,score:float,priority:string,name:string}>
     */
    public function match(string $text, array $topics): array
    {
        $haystack = mb_strtolower($text);
        $matches = [];
        foreach ($topics as $topic) {
            if (isset($topic['enabled']) && !(int) $topic['enabled']) {
                continue;
            }
            $terms = $this->terms($topic);
            $hits = 0;
            foreach ($terms as $term) {
                if ($term !== '' && $this->containsTerm($haystack, $term)) {
                    $hits++;
                }
            }
            if ($hits === 0) {
                continue;
            }
            $matches[] = [
                'topic_id' => (int) $topic['id'],
                'score' => min(1.0, $hits / max(1, count($terms))),
                'priority' => (string) ($topic['priority'] ?? 'optional'),
                'name' => (string) ($topic['name'] ?? ''),
            ];
        }
        usort($matches, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        return $matches;
    }

    /** @param array<string, mixed> $topic @return list<string> */
    public function terms(array $topic): array
    {
        $terms = [];
        $raw = $topic['include_terms_json'] ?? null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $term) {
                    $terms[] = mb_strtolower(trim((string) $term));
                }
            }
        } elseif (is_array($raw)) {
            foreach ($raw as $term) {
                $terms[] = mb_strtolower(trim((string) $term));
            }
        }
        $slug = (string) ($topic['slug'] ?? '');
        foreach (self::ALIASES[$slug] ?? [] as $alias) {
            $terms[] = $alias;
        }
        $name = mb_strtolower((string) ($topic['name'] ?? ''));
        foreach (preg_split('/[^a-z0-9]+/i', $name) ?: [] as $part) {
            if (strlen($part) > 2) {
                $terms[] = $part;
            }
        }
        $slugWords = str_replace('-', ' ', mb_strtolower($slug));
        foreach (preg_split('/\s+/', $slugWords) ?: [] as $part) {
            if (strlen($part) > 2) {
                $terms[] = $part;
            }
        }
        return array_values(array_unique(array_filter($terms, static fn (string $t): bool => $t !== '')));
    }

    /** @param list<array{priority:string}> $matches */
    public function topicPoints(array $matches): int
    {
        $best = 0;
        foreach ($matches as $match) {
            $points = match ($match['priority']) {
                'essential' => 30,
                'preferred' => 20,
                default => 10,
            };
            $best = max($best, $points);
        }
        return $best;
    }

    private function containsTerm(string $haystack, string $term): bool
    {
        if (strlen($term) <= 2) {
            return (bool) preg_match('/\b' . preg_quote($term, '/') . '\b/u', $haystack);
        }
        return str_contains($haystack, $term);
    }
}
