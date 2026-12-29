<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Http;

use MorningBrief\Domain\Security\SsrfGuard;

final class SafeHttpClient
{
    public const MAX_FEED_REDIRECTS = 3;

    public function __construct(
        private readonly SsrfGuard $ssrf = new SsrfGuard(),
        private readonly int $timeout = 15,
        private readonly int $maxBytes = 1_500_000,
        private readonly ?\Closure $feedTransport = null,
    ) {
    }

    /**
     * @param array<string, string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,elapsed_ms:int}
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, bool $guardSsrf = true): array
    {
        if ($guardSsrf) {
            $this->ssrf->assertPublicHttpUrl($url);
        }
        $started = hrtime(true);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('Unable to start HTTP request.');
        }
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_USERAGENT => 'MorningBrief/0.1 (+https://niklouch.com/projects/MorningBriefing/)',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$responseHeaders): int {
                $len = strlen($header);
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new \RuntimeException('HTTP request failed: ' . $error);
        }
        $payload = (string) $raw;
        if (strlen($payload) > $this->maxBytes) {
            $payload = substr($payload, 0, $this->maxBytes);
        }
        if ($status >= 300 && $status < 400 && isset($responseHeaders['location'])) {
            $next = $this->absolutise($url, $responseHeaders['location']);
            if ($guardSsrf) {
                $this->ssrf->assertPublicHttpUrl($next);
            }
            return $this->request($method, $next, $headers, $body, $guardSsrf);
        }
        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => $payload,
            'elapsed_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ];
    }

    /**
     * GETs a public feed. Every redirect hop is re-validated, the connection is pinned to a
     * validated address, and the whole exchange shares one timeout and one size cap.
     *
     * @param array<string, string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,url:string}
     */
    public function fetchFeed(string $url, array $headers = [], ?float $timeout = null): array
    {
        $deadline = microtime(true) + ($timeout ?? $this->timeout);
        for ($hop = 0; $hop <= self::MAX_FEED_REDIRECTS; $hop++) {
            $ips = $this->ssrf->assertPublicHttpUrl($url);
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new FeedFetchException('feed_timeout', 'The feed took too long to respond.');
            }
            $parts = parse_url($url);
            $scheme = strtolower((string) $parts['scheme']);
            $host = strtolower(trim((string) $parts['host'], '[]'));
            $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
            $ip = $this->preferredIp($ips);
            $response = $this->feedTransport !== null
                ? ($this->feedTransport)($url, $headers, $ip, $remaining)
                : $this->curlFeed($url, $headers, $host, $port, $ip, $remaining);
            if (strlen($response['body']) > $this->maxBytes) {
                throw new FeedFetchException('feed_too_large', 'The feed is larger than the size limit.');
            }
            $status = (int) $response['status'];
            if (!in_array($status, [301, 302, 303, 307, 308], true)) {
                return $response + ['url' => $url];
            }
            $location = trim($response['headers']['location'] ?? '');
            if ($location === '') {
                throw new FeedFetchException('feed_bad_redirect', 'The feed redirected without a destination.');
            }
            $next = $this->resolveLocation($url, $location);
            $nextHost = strtolower((string) parse_url($next, PHP_URL_HOST));
            if ($nextHost !== strtolower((string) $parts['host'])) {
                $headers = [];
            }
            $url = $next;
        }
        throw new FeedFetchException('feed_too_many_redirects', 'The feed redirected too many times.');
    }

    /**
     * @param array<string, string> $headers
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function curlFeed(string $url, array $headers, string $host, int $port, string $ip, float $remaining): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new FeedFetchException('feed_unreachable', 'Unable to initialise HTTP client.');
        }
        $responseHeaders = [];
        $body = '';
        $tooLarge = false;
        $headerList = ['User-Agent: MorningBrief/0.1 (+https://niklouch.com/projects/MorningBriefing/)', 'Accept: application/rss+xml, application/atom+xml, application/xml, text/xml;q=0.9, */*;q=0.5'];
        if (isset($headers['Accept'])) {
            array_pop($headerList);
        }
        foreach ($headers as $name => $value) {
            $headerList[] = $name . ': ' . str_replace(["\r", "\n"], '', $value);
        }
        $millis = max(1, (int) round($remaining * 1000));
        $pinned = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => min($millis, 3000),
            CURLOPT_TIMEOUT_MS => $millis,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $pinned],
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => $headerList,
            CURLOPT_MAXFILESIZE => $this->maxBytes,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$responseHeaders): int {
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => function ($curl, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > $this->maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($tooLarge || $errno === CURLE_FILESIZE_EXCEEDED) {
            throw new FeedFetchException('feed_too_large', 'The feed is larger than the size limit.');
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new FeedFetchException('feed_timeout', 'The feed took too long to respond.');
        }
        if ($ok === false) {
            throw new FeedFetchException('feed_unreachable', 'Could not reach the feed: ' . $error);
        }
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $body];
    }

    /** @param list<string> $ips */
    private function preferredIp(array $ips): string
    {
        foreach ($ips as $ip) {
            if (!str_contains($ip, ':')) {
                return $ip;
            }
        }
        return $ips[0];
    }

    private function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return $parts['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $path = (string) ($parts['path'] ?? '/');
        if (str_starts_with($location, '?')) {
            return $origin . $path . $location;
        }
        $dir = substr($path, 0, (int) strrpos($path, '/') + 1) ?: '/';
        return $origin . $dir . $location;
    }

    private function absolutise(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        if (str_starts_with($location, '/')) {
            return $scheme . '://' . $host . $location;
        }
        $path = $parts['path'] ?? '/';
        $dir = rtrim(str_replace('\\', '/', dirname($path)), '/');
        return $scheme . '://' . $host . $dir . '/' . $location;
    }
}
