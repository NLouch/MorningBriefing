<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

final class FixtureFeedCatalog
{
    public function __construct(private readonly string $directory)
    {
    }

    public function xmlFor(string $url): ?string
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === '' || !preg_match('/^[a-z0-9.-]+$/', $host)) {
            return null;
        }
        $path = $this->directory . '/' . $host . '.xml';
        if (!is_file($path)) {
            return null;
        }
        $xml = file_get_contents($path);
        return $xml === false ? null : $xml;
    }
}
