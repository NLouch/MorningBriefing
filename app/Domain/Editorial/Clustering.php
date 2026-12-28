<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Editorial;

final class Clustering
{
    public function __construct(private readonly Ranking $ranking = new Ranking())
    {
    }

    /**
     * @param list<array<string, mixed>> $articles
     * @return list<array{title:string,fingerprint:string,articles:list<array<string, mixed>>}>
     */
    public function cluster(array $articles, float $titleThreshold = 0.7, int $eventGapHours = 48): array
    {
        $clusters = [];
        foreach ($articles as $article) {
            $placed = false;
            foreach ($clusters as &$cluster) {
                if ($this->sameEvent($cluster, $article, $titleThreshold, $eventGapHours)) {
                    $cluster['articles'][] = $article;
                    $placed = true;
                    break;
                }
            }
            unset($cluster);
            if (!$placed) {
                $clusters[] = [
                    'title' => (string) $article['title'],
                    'fingerprint' => $this->clusterFingerprint($article),
                    'articles' => [$article],
                ];
            }
        }
        return $clusters;
    }

    /** @param array{title:string,fingerprint:string,articles:list<array<string, mixed>>} $cluster */
    private function sameEvent(array $cluster, array $article, float $titleThreshold, int $eventGapHours): bool
    {
        $fingerprint = (string) ($article['fingerprint'] ?? '');
        foreach ($cluster['articles'] as $existing) {
            if ($fingerprint !== '' && $fingerprint === (string) ($existing['fingerprint'] ?? '')) {
                return true;
            }
        }
        if ($this->ranking->titleOverlap($cluster['title'], (string) $article['title']) < $titleThreshold) {
            return false;
        }
        return $this->withinEventGap($cluster['articles'][0] ?? [], $article, $eventGapHours);
    }

    /** @param array<string, mixed> $left @param array<string, mixed> $right */
    private function withinEventGap(array $left, array $right, int $eventGapHours): bool
    {
        $a = $this->stamp($left['published_at'] ?? null);
        $b = $this->stamp($right['published_at'] ?? null);
        if ($a === null || $b === null) {
            return true;
        }
        return abs($a->getTimestamp() - $b->getTimestamp()) <= ($eventGapHours * 3600);
    }

    private function stamp(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $article */
    private function clusterFingerprint(array $article): string
    {
        $title = mb_strtolower(trim((string) ($article['title'] ?? '')));
        return hash('sha256', $title);
    }
}
