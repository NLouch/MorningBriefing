<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Editorial;

final class Ranking
{
    /**
     * @param array{topic:int,significance:int,novelty:int,evidence:int,geo:int,feedback:int} $parts
     * @return array{score:float,breakdown:array<string,int>}
     */
    public function score(array $parts): array
    {
        $topic = max(0, min(30, $parts['topic']));
        $significance = max(0, min(25, $parts['significance']));
        $novelty = max(0, min(20, $parts['novelty']));
        $evidence = max(0, min(15, $parts['evidence']));
        $geo = max(0, min(10, $parts['geo']));
        $feedback = max(-10, min(10, $parts['feedback']));
        $raw = $topic + $significance + $novelty + $evidence + $geo + $feedback;
        $score = max(0, min(100, $raw));
        return [
            'score' => (float) $score,
            'breakdown' => [
                'topic' => $topic,
                'significance' => $significance,
                'novelty' => $novelty,
                'evidence' => $evidence,
                'geo' => $geo,
                'feedback' => $feedback,
            ],
        ];
    }

    public function titleOverlap(string $a, string $b): float
    {
        $ta = $this->tokens($a);
        $tb = $this->tokens($b);
        if ($ta === [] || $tb === []) {
            return 0.0;
        }
        $intersect = count(array_intersect($ta, $tb));
        $union = count(array_unique(array_merge($ta, $tb)));
        return $union === 0 ? 0.0 : $intersect / $union;
    }

    /** @return list<string> */
    private function tokens(string $title): array
    {
        $norm = mb_strtolower(preg_replace('/[^a-z0-9\s]/i', ' ', $title) ?? $title);
        $parts = preg_split('/\s+/', trim($norm)) ?: [];
        return array_values(array_filter($parts, static fn (string $t): bool => strlen($t) > 2));
    }
}
