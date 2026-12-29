<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\SafeHttpClient;

/** Fetches a short excerpt of a public article page when the publisher's robots rules allow it. */
final class ArticleExcerpt
{
    public const LIMIT = 1200;
    private const AGENTS = ['morningbrief', 'gptbot', 'chatgpt-user', 'oai-searchbot', 'ccbot'];

    /** @var array<string, ?string> */
    private array $robots = [];

    public function __construct(private readonly SafeHttpClient $http)
    {
    }

    public function fetch(string $url, float $timeout = 4.0): ?string
    {
        $deadline = microtime(true) + $timeout;
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $origin = strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        try {
            if (!array_key_exists($origin, $this->robots)) {
                $this->robots[$origin] = null;
                $r = $this->http->fetchFeed($origin . '/robots.txt', [], $timeout / 2);
                $status = (int) $r['status'];
                $this->robots[$origin] = match (true) {
                    $status === 200 => substr($r['body'], 0, 500_000),
                    $status === 404 || $status === 410 => '',
                    default => null,
                };
            }
            $robots = $this->robots[$origin];
            if ($robots === null || !self::allowed($robots, ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''))) {
                return null;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0.2) {
                return null;
            }
            $page = $this->http->fetchFeed($url, ['Accept' => 'text/html'], $left);
        } catch (\Throwable) {
            return null;
        }
        $type = strtolower($page['headers']['content-type'] ?? '');
        $final = (string) ($page['url'] ?? $url);
        if ((int) $page['status'] !== 200 || !str_contains($type, 'html') || strcasecmp((string) parse_url($final, PHP_URL_HOST), (string) $parts['host']) !== 0) {
            return null;
        }
        if (preg_match('/noai|noindex|none/i', $page['headers']['x-robots-tag'] ?? '') === 1) {
            return null;
        }
        return self::extract($page['body']);
    }

    public static function allowed(string $robots, string $path): bool
    {
        $groups = [];
        $agents = [];
        $inRules = false;
        foreach (preg_split('/\r\n|\r|\n/', $robots) ?: [] as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            if (!str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'user-agent') {
                if ($inRules) {
                    $agents = [];
                    $inRules = false;
                }
                $agents[] = strtolower($value);
                $groups[strtolower($value)] ??= [];
            } elseif ($field === 'allow' || $field === 'disallow') {
                $inRules = true;
                if ($value !== '') {
                    foreach ($agents as $agent) {
                        $groups[$agent][] = [$field === 'allow', $value];
                    }
                }
            } elseif ($field === 'content-signal' && preg_match('/ai-input\s*=\s*no/i', $value) === 1) {
                return false;
            }
        }
        foreach (self::AGENTS as $agent) {
            $rules = $groups[$agent] ?? ($agent === 'morningbrief' ? ($groups['*'] ?? []) : []);
            $best = -1;
            $allow = true;
            foreach ($rules as [$ok, $pattern]) {
                $regex = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($pattern, '#')) . '#';
                if (@preg_match($regex, $path) === 1 && (strlen($pattern) > $best || (strlen($pattern) === $best && $ok))) {
                    $best = strlen($pattern);
                    $allow = $ok;
                }
            }
            if (!$allow) {
                return false;
            }
        }
        return true;
    }

    public static function extract(string $html): ?string
    {
        if (trim($html) === '' || preg_match('/"isAccessibleForFree"\s*:\s*"?(false|False)"?/', $html) === 1) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $loaded = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return null;
        }
        foreach ($doc->getElementsByTagName('meta') as $meta) {
            $name = strtolower($meta->getAttribute('name'));
            if (in_array($name, ['robots', 'gptbot', 'morningbrief'], true) && preg_match('/noai|noindex|none|nosnippet/i', $meta->getAttribute('content')) === 1) {
                return null;
            }
        }
        foreach (['script', 'style', 'nav', 'aside', 'footer', 'header', 'figure', 'form', 'noscript'] as $tag) {
            foreach (iterator_to_array($doc->getElementsByTagName($tag)) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }
        $root = $doc->getElementsByTagName('article')->item(0) ?? $doc->getElementsByTagName('main')->item(0);
        if ($root === null) {
            return null;
        }
        $text = '';
        foreach ($root->getElementsByTagName('p') as $p) {
            $para = trim((string) preg_replace('/\s+/u', ' ', $p->textContent));
            if (mb_strlen($para) < 60) {
                continue;
            }
            $text .= ($text === '' ? '' : ' ') . $para;
            if (mb_strlen($text) >= self::LIMIT) {
                break;
            }
        }
        return mb_strlen($text) >= 200 ? mb_substr($text, 0, self::LIMIT) : null;
    }
}
