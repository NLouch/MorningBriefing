<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

final class FeedParser
{
    /**
     * @return list<array{title:string,url:string,summary:string,published_at:?string,guid:?string,author:?string,language:?string}>
     */
    public function parse(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $loaded = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new \RuntimeException('Feed XML could not be parsed.');
        }
        $items = [];
        foreach ($doc->getElementsByTagName('item') as $item) {
            $items[] = $this->rssItem($item);
        }
        if ($items === []) {
            foreach ($doc->getElementsByTagName('entry') as $entry) {
                $items[] = $this->atomEntry($entry);
            }
        }
        return $items;
    }

    /** @return array{title:string,url:string,summary:string,published_at:?string,guid:?string,author:?string,language:?string} */
    private function rssItem(\DOMElement $item): array
    {
        $author = $this->text($item, 'author') ?: $this->text($item, 'dc:creator');
        return [
            'title' => $this->plain($this->text($item, 'title')),
            'url' => $this->text($item, 'link'),
            'summary' => $this->plain($this->text($item, 'description')),
            'published_at' => $this->date($this->text($item, 'pubDate')),
            'guid' => $this->text($item, 'guid') ?: null,
            'author' => $author !== '' ? $this->plain($author) : null,
            'language' => null,
        ];
    }

    /** @return array{title:string,url:string,summary:string,published_at:?string,guid:?string,author:?string,language:?string} */
    private function atomEntry(\DOMElement $entry): array
    {
        $url = '';
        foreach ($entry->getElementsByTagName('link') as $link) {
            $href = $link->getAttribute('href');
            if ($href !== '') {
                $url = $href;
                break;
            }
        }
        $summary = $this->text($entry, 'summary') ?: $this->text($entry, 'content');
        $author = '';
        foreach ($entry->getElementsByTagName('author') as $node) {
            $author = trim($node->textContent ?? '');
            if ($author !== '') {
                break;
            }
        }
        return [
            'title' => $this->plain($this->text($entry, 'title')),
            'url' => $url,
            'summary' => $this->plain($summary),
            'published_at' => $this->date($this->text($entry, 'updated') ?: $this->text($entry, 'published')),
            'guid' => $this->text($entry, 'id') ?: null,
            'author' => $author !== '' ? $this->plain($author) : null,
            'language' => $entry->getAttribute('xml:lang') ?: null,
        ];
    }

    private function text(\DOMElement $el, string $tag): string
    {
        $nodes = $el->getElementsByTagName($tag);
        if ($nodes->length === 0) {
            return '';
        }
        return trim($nodes->item(0)?->textContent ?? '');
    }

    private function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        return mb_substr(trim($text), 0, 500);
    }

    private function date(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        } catch (\Throwable) {
            return null;
        }
    }
}
