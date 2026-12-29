<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

final class FeedParser
{
    /** @return list<array{title:string,url:string,summary:string,published_at:?string,guid:?string,author:?string,language:?string}> */
    public function parse(string $xml, ?int $maxItems = null, bool $requireFeedRoot = false): array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw new \RuntimeException('Feed XML contains a DTD, which is not allowed.');
        }
        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $loaded = trim($xml) !== '' && $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $doc->documentElement === null) {
            throw new \RuntimeException('Feed XML could not be parsed.');
        }
        $root = strtolower((string) $doc->documentElement->localName);
        if ($requireFeedRoot && !in_array($root, ['rss', 'feed', 'rdf'], true)) {
            throw new \RuntimeException('The response is not an RSS or Atom feed.');
        }
        $language = null;
        foreach ($doc->getElementsByTagName('language') as $node) {
            $language = trim($node->textContent) ?: null;
            break;
        }
        $language ??= $doc->documentElement->getAttribute('xml:lang') ?: null;
        if ($language !== null) {
            $language = mb_substr($language, 0, 16);
        }
        $nodes = $doc->getElementsByTagName('item');
        $atom = false;
        if ($nodes->length === 0 && $root === 'feed') {
            $nodes = $doc->getElementsByTagName('entry');
            $atom = true;
        }
        $items = [];
        foreach ($nodes as $node) {
            if ($maxItems !== null && count($items) >= $maxItems) {
                break;
            }
            $items[] = $atom ? $this->atomItem($node, $language) : $this->rssItem($node, $language);
        }
        return $items;
    }

    /** @return array{title:string,url:string,summary:string,published_at:?string,guid:?string,author:?string,language:?string} */
    private function rssItem(\DOMElement $node, ?string $language): array
    {
        $title = $this->child($node, 'title');
        $link = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === 'link') {
                $candidate = trim($child->textContent);
                if ($candidate !== '') {
                    $link = $candidate;
                    break;
                }
                if ($link === '' && in_array($child->getAttribute('rel'), ['', 'alternate'], true)) {
                    $link = $child->getAttribute('href');
                }
            }
        }
        $guid = $this->child($node, 'guid');
        if ($link === '' && preg_match('#^https?://#i', $guid) === 1) {
            $link = $guid;
        }
        $author = $this->child($node, 'author') ?: $this->child($node, 'creator');
        return [
            'guid' => $guid !== '' ? $guid : null,
            'title' => $this->plain($title, 500),
            'url' => $link,
            'summary' => $this->plain($this->child($node, 'description') ?: $this->child($node, 'encoded')),
            'excerpt' => $this->excerpt($this->child($node, 'description'), $this->child($node, 'encoded')),
            'published_at' => $this->date($this->child($node, 'pubDate') ?: $this->child($node, 'date')),
            'author' => $author !== '' ? $this->plain($author) : null,
            'language' => $language,
        ];
    }

    /** @return array{title:string,url:string,summary:string,published_at:?string,guid:?string,author:?string,language:?string} */
    private function atomItem(\DOMElement $node, ?string $language): array
    {
        $title = $this->child($node, 'title');
        $link = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === 'link'
                && in_array($child->getAttribute('rel'), ['', 'alternate'], true)) {
                $link = $child->getAttribute('href') ?: trim($child->textContent);
                break;
            }
        }
        $id = $this->child($node, 'id');
        $author = null;
        foreach ($node->getElementsByTagName('author') as $authorNode) {
            $author = $this->child($authorNode, 'name') ?: (trim($authorNode->textContent) ?: null);
            break;
        }
        return [
            'guid' => $id !== '' ? $id : null,
            'title' => $this->plain($title, 500),
            'url' => $link,
            'summary' => $this->plain($this->child($node, 'summary') ?: $this->child($node, 'content')),
            'excerpt' => $this->excerpt($this->child($node, 'summary'), $this->child($node, 'content')),
            'published_at' => $this->date($this->child($node, 'published') ?: $this->child($node, 'updated')),
            'author' => $author !== null ? $this->plain($author) : null,
            'language' => $language,
        ];
    }

    private function child(\DOMElement $node, string $localName): string
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $localName) {
                return trim($child->textContent);
            }
        }
        return '';
    }

    /** A longer excerpt of the feed's own text, used only for live research. */
    private function excerpt(string $summary, string $content): string
    {
        $spaced = static fn (string $v): string => (string) preg_replace('#</(p|div|li|h[1-6])>|<br\s*/?>#i', ' ', $v);
        $a = $this->plain($spaced($summary), ArticleExcerpt::LIMIT);
        $b = $this->plain($spaced($content), ArticleExcerpt::LIMIT);
        return (string) preg_replace('/\s*(Continue reading|Read more)(\.\.\.|…)?$/i', '', mb_strlen($b) > mb_strlen($a) ? $b : $a);
    }

    private function plain(string $value, int $limit = 500): string
    {
        $stripped = strip_tags($value);
        $decoded = html_entity_decode($stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_substr(trim(preg_replace('/\s+/', ' ', $decoded) ?? ''), 0, $limit);
    }

    private function date(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        try {
            $date = (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
            $year = (int) $date->format('Y');
            return $year < 1970 || $year > 9999 ? null : $date->format('Y-m-d H:i:s.u');
        } catch (\Throwable) {
            return null;
        }
    }
}
