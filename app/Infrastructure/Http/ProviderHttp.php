<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Http;

/** Bounded HTTPS calls to fixed provider hosts. Redirects are never followed. */
final class ProviderHttp
{
    public function __construct(private readonly ?\Closure $transport = null, private readonly bool $mock = false)
    {
    }

    /** Returns a loopback mock URL only for local or test environments. */
    public static function mockUrl(array $config, string $provider): ?string
    {
        $mock = (string) ($config['providers'][$provider]['mock_url'] ?? '');
        if ($mock !== '' && in_array($config['env'] ?? '', ['local', 'test'], true)
            && preg_match('#^http://127\.0\.0\.1:\d{2,5}(/[a-z0-9/_-]*)?$#', $mock) === 1) {
            return rtrim($mock, '/');
        }
        return null;
    }

    /**
     * @param array<string, string> $headers
     * @param string|array<string, mixed>|null $body
     * @return array{status:int,body:string,sent:bool}
     */
    public function call(string $method, string $url, #[\SensitiveParameter] array $headers = [], string|array|null $body = null, int $timeout = 20, int $maxBytes = 4_000_000): array
    {
        if ($this->transport !== null) {
            $r = ($this->transport)($method, $url, $headers, $body);
            $out = $r['body'] ?? '';
            return ['status' => (int) $r['status'], 'body' => is_array($out) ? (string) json_encode($out) : (string) $out, 'sent' => $r['sent'] ?? true];
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $data = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $this->mock ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$data, $maxBytes): int {
                if (strlen($data) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $data .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($ok === false) {
            return ['status' => 0, 'body' => '', 'sent' => !in_array($errno, [6, 7, 35, 60], true)];
        }
        return ['status' => $status, 'body' => $data, 'sent' => true];
    }
}
