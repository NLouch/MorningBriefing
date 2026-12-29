<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Package;

/** Builds and checks the private RSS 2.0 podcast feed. */
final class PodcastFeed
{
    public const ITUNES = 'http://www.itunes.com/dtds/podcast-1.0.dtd';
    public const PODCAST = 'https://podcastindex.org/namespace/1.0';
    public const CONTENT = 'http://purl.org/rss/1.0/modules/content/';
    public const ATOM = 'http://www.w3.org/2005/Atom';

    public static function mediaUrl(string $base, string $token, string $uuid, string $kind): string
    {
        return $base . '/podcast/' . $token . '/media/' . $uuid . '/' . $kind;
    }

    /**
     * @param list<array{public_id:string,guid:string,title:string,summary:string,notes:string,published_at:string,duration_ms:int,bytes:int,art:string}> $items
     */
    public static function build(string $base, string $token, array $programme, array $items): string
    {
        $x = self::x(...);
        $name = (string) ($programme['name'] ?? 'The Morning Brief');
        $description = (string) ($programme['description'] ?? '') ?: 'Private daily news programme. Synthetic narration.';
        $author = (string) ($programme['wordmark'] ?? '') ?: $name;
        $built = $items !== [] ? $items[0]['published_at'] : '2000-01-01 00:00:00';
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:itunes="' . self::ITUNES . '" xmlns:podcast="' . self::PODCAST . '" xmlns:content="' . self::CONTENT . '" xmlns:atom="' . self::ATOM . '">' . "\n<channel>\n"
            . '<title>' . $x($name) . "</title>\n"
            . '<link>' . $x($base . '/') . "</link>\n"
            . '<description>' . $x($description) . "</description>\n"
            . "<language>en-gb</language>\n"
            . '<lastBuildDate>' . self::date($built) . "</lastBuildDate>\n"
            . '<atom:link href="' . $x($base . '/podcast/' . $token . '/feed.xml') . "\" rel=\"self\" type=\"application/rss+xml\"/>\n"
            . '<itunes:author>' . $x($author) . "</itunes:author>\n"
            . '<itunes:owner><itunes:name>' . $x($author) . "</itunes:name></itunes:owner>\n"
            . '<itunes:summary>' . $x($description) . "</itunes:summary>\n"
            . "<itunes:type>episodic</itunes:type>\n"
            . "<itunes:explicit>false</itunes:explicit>\n"
            . "<itunes:block>Yes</itunes:block>\n"
            . "<itunes:category text=\"News\"><itunes:category text=\"Daily News\"/></itunes:category>\n";
        if ($items !== []) {
            $art = $x(self::mediaUrl($base, $token, $items[0]['public_id'], $items[0]['art']));
            $out .= '<itunes:image href="' . $art . "\"/>\n<image><url>{$art}</url><title>" . $x($name) . '</title><link>' . $x($base . '/') . "</link></image>\n";
        }
        foreach ($items as $i) {
            $m = static fn (string $kind): string => $x(self::mediaUrl($base, $token, $i['public_id'], $kind));
            $out .= "<item>\n"
                . '<title>' . $x($i['title']) . "</title>\n"
                . '<guid isPermaLink="false">' . $x($i['guid']) . "</guid>\n"
                . '<link>' . $x($base . '/episodes/' . $i['public_id']) . "</link>\n"
                . '<description>' . $x($i['notes']) . "</description>\n"
                . '<content:encoded>' . $x($i['notes']) . "</content:encoded>\n"
                . '<pubDate>' . self::date($i['published_at']) . "</pubDate>\n"
                . '<enclosure url="' . $m('audio.mp3') . '" length="' . (int) $i['bytes'] . "\" type=\"audio/mpeg\"/>\n"
                . '<itunes:title>' . $x($i['title']) . "</itunes:title>\n"
                . '<itunes:summary>' . $x($i['summary']) . "</itunes:summary>\n"
                . '<itunes:duration>' . max(1, (int) round($i['duration_ms'] / 1000)) . "</itunes:duration>\n"
                . "<itunes:episodeType>full</itunes:episodeType>\n"
                . "<itunes:explicit>false</itunes:explicit>\n"
                . '<itunes:image href="' . $m($i['art']) . "\"/>\n"
                . '<podcast:chapters url="' . $m('chapters.json') . "\" type=\"application/json+chapters\"/>\n"
                . '<podcast:transcript url="' . $m('transcript.vtt') . "\" type=\"text/vtt\" language=\"en\"/>\n"
                . "</item>\n";
        }
        return $out . "</channel>\n</rss>\n";
    }

    /** @return list<string> Problems found in a feed. */
    public static function problems(string $xml, string $base): array
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return ['The feed is not valid XML.'];
        }
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('itunes', self::ITUNES);
        $xp->registerNamespace('podcast', self::PODCAST);
        $problems = [];
        foreach (['title', 'link', 'description', 'language', 'lastBuildDate', 'itunes:author', 'itunes:explicit', 'itunes:category', 'itunes:type'] as $field) {
            if ($xp->query('/rss/channel/' . $field)->length === 0) {
                $problems[] = 'The feed is missing ' . $field . '.';
            }
        }
        $guids = [];
        $items = $xp->query('/rss/channel/item');
        if ($items->length > 0 && $xp->query('/rss/channel/itunes:image/@href')->length === 0) {
            $problems[] = 'The feed has no programme artwork.';
        }
        foreach ($items as $item) {
            $guid = $xp->evaluate('string(guid)', $item);
            if ($guid === '' || isset($guids[$guid])) {
                $problems[] = 'An episode has a missing or repeated GUID.';
            }
            $guids[$guid] = true;
            foreach (['title', 'description', 'link', 'pubDate', 'itunes:duration'] as $field) {
                if (trim((string) $xp->evaluate('string(' . $field . ')', $item)) === '') {
                    $problems[] = 'An episode is missing ' . $field . '.';
                }
            }
            if ((int) $xp->evaluate('string(enclosure/@length)', $item) <= 0 || $xp->evaluate('string(enclosure/@type)', $item) !== 'audio/mpeg') {
                $problems[] = 'An episode enclosure has no length or the wrong type.';
            }
            foreach (['enclosure/@url', 'itunes:image/@href', 'podcast:chapters/@url', 'podcast:transcript/@url'] as $attr) {
                if (!str_starts_with((string) $xp->evaluate('string(' . $attr . ')', $item), $base . '/podcast/')) {
                    $problems[] = 'An episode media link is missing or points elsewhere.';
                }
            }
            if (strtotime((string) $xp->evaluate('string(pubDate)', $item)) === false) {
                $problems[] = 'An episode has an invalid publication date.';
            }
        }
        return array_values(array_unique($problems));
    }

    private static function date(string $utc): string
    {
        return gmdate('D, d M Y H:i:s +0000', (int) strtotime($utc . ' UTC'));
    }

    private static function x(string $value): string
    {
        $value = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($value, 'UTF-8'));
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
