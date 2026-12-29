<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Editorial\CanonicalUrl;
use MorningBrief\Domain\Editorial\Exclusions;
use MorningBrief\Domain\Research\LiveDraftContent;
use MorningBrief\Infrastructure\Adapters\ArticleExcerpt;
use MorningBrief\Infrastructure\Adapters\RssFeedAdapter;
use MorningBrief\Infrastructure\Http\SafeHttpClient;

/** Adds a little more source text to a batch of stories before research. */
final class SourceEnricher
{
    private const BUDGET = 12.0;
    private const SHORT = 800;

    public function __construct(private readonly SafeHttpClient $http)
    {
    }

    public function enrich(array $stories, array $rules): array
    {
        $deadline = microtime(true) + self::BUDGET;
        $pages = new ArticleExcerpt($this->http);
        $canonical = new CanonicalUrl();
        $exclusions = new Exclusions();
        $feeds = [];
        foreach ($stories as &$story) {
            foreach ($story['sources'] as $i => &$source) {
                $text = (string) $source['text'];
                $kind = (string) ($source['kind'] ?? 'feed_summary');
                $feed = (string) ($source['feed'] ?? '');
                if ($feed !== '' && mb_strlen($text) >= 450 && mb_strlen($text) <= 500 && microtime(true) < $deadline) {
                    if (!isset($feeds[$feed])) {
                        $feeds[$feed] = [];
                        try {
                            $result = (new RssFeedAdapter($this->http))->execute(['url' => $feed, 'timeout' => min(4.0, $deadline - microtime(true))], 'enrich');
                            foreach ($result->data['items'] ?? [] as $item) {
                                try {
                                    $feeds[$feed][$canonical->normalise((string) $item['url'])] = (string) ($item['excerpt'] ?? '');
                                } catch (\Throwable) {
                                }
                            }
                        } catch (\Throwable) {
                        }
                    }
                    $more = $feeds[$feed][$canonical->normalise((string) $source['url'])] ?? '';
                    if (mb_strlen($more) > mb_strlen($text) + 100 && !$exclusions->evaluate($more, $rules)['blocked']) {
                        $text = LiveDraftContent::redact($more);
                        $kind = 'feed_excerpt';
                    }
                }
                if ($i === 0 && mb_strlen($text) < self::SHORT && microtime(true) < $deadline - 0.5) {
                    $page = $pages->fetch((string) $source['url'], min(4.0, $deadline - microtime(true)));
                    if ($page !== null && mb_strlen($page) > mb_strlen($text) + 100 && !$exclusions->evaluate($page, $rules)['blocked']) {
                        $text = LiveDraftContent::redact(mb_substr(trim($text . ' ' . $page), 0, ArticleExcerpt::LIMIT + 300));
                        $kind = 'article_excerpt';
                    }
                }
                $source['text'] = $text;
                $source['kind'] = $kind;
            }
            unset($source);
        }
        unset($story);
        return $stories;
    }
}
