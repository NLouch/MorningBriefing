<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

final class FixtureFeedCatalog
{
    public function __construct(private readonly string $directory)
    {
    }

    public function xmlFor(string $url, ?\DateTimeImmutable $anchor = null): ?string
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
        if ($xml === false) {
            return null;
        }
        return $this->dateRelativeTo($xml, $anchor ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    private function dateRelativeTo(string $xml, \DateTimeImmutable $anchor): string
    {
        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $loaded = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return $xml;
        }
        $anchor = $anchor->setTimezone(new \DateTimeZone('UTC'));
        foreach ($doc->getElementsByTagName('pubDate') as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $offset = trim($node->getAttribute('fixture-offset'));
            if ($offset === '') {
                continue;
            }
            try {
                $dated = $anchor->modify($offset);
            } catch (\Throwable) {
                continue;
            }
            $node->nodeValue = $dated->format('D, d M Y H:i:s') . ' GMT';
        }
        $rewritten = $doc->saveXML();
        return is_string($rewritten) ? $rewritten : $xml;
    }
}
