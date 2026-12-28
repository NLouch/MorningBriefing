<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Http;

use MorningBrief\Domain\Security\SsrfGuard;

final class SafeHttpClient
{
    public function __construct(
        private readonly SsrfGuard $ssrf = new SsrfGuard(),
        private readonly int $timeout = 15,
        private readonly int $maxBytes = 1_500_000,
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
