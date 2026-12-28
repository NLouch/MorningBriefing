<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Editorial;

final class CanonicalUrl
{
    private const TRACKING = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
        'fbclid', 'gclid', 'mc_cid', 'mc_eid', 'igshid',
    ];

    public function normalise(string $url): string
    {
        $parts = parse_url(trim($url));
        if ($parts === false || !isset($parts['host'])) {
            throw new \InvalidArgumentException('Cannot canonicalise URL.');
        }
        $scheme = strtolower($parts['scheme'] ?? 'https');
        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '/';
        $path = $path === '' ? '/' : $path;
        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
            foreach (self::TRACKING as $key) {
                unset($query[$key]);
            }
            ksort($query);
        }
        $canonical = $scheme . '://' . $host . $path;
        if ($query !== []) {
            $canonical .= '?' . http_build_query($query);
        }
        return $canonical;
    }

    public function hash(string $url): string
    {
        return hash('sha256', $this->normalise($url));
    }
}
