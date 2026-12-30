<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

/** OpenAI Responses API in background mode. Redirects are never followed. */
final class OpenAiResponses
{
    public const BASE_URL = 'https://api.openai.com/v1';
    /** 768×768 is 589,824 pixels, below the 655,360 minimum for GPT Image 2.6/2.5 Sunburst and Flare. 816 is the next multiple of 16 whose square meets that floor. */
    public const IMAGE_SIZE = '816x816';
    public const IMAGE_SIDE = 816;
    /** Quality defaults to auto, which can choose any named level. Medium is an explicit modest setting. */
    public const IMAGE_QUALITY = 'medium';
    private const TIMEOUT = 15;

    public function __construct(private readonly ?\Closure $transport = null, private readonly string $baseUrl = self::BASE_URL)
    {
    }

    /** A mocked endpoint is honoured only for local or test environments on the loopback address. */
    public static function fromConfig(array $config): self
    {
        $mock = (string) ($config['providers']['openai']['mock_url'] ?? '');
        if ($mock !== '' && in_array($config['env'] ?? '', ['local', 'test'], true)
            && preg_match('#^http://127\.0\.0\.1:\d{2,5}(/[a-z0-9/_-]*)?$#', $mock) === 1) {
            return new self(null, rtrim($mock, '/'));
        }
        return new self();
    }

    public function isMock(): bool
    {
        return $this->baseUrl !== self::BASE_URL;
    }

    public static function request(string $model, string $name, string $instructions, string $input, array $schema, int $maxOutput): array
    {
        $payload = [
            'model' => $model,
            'input' => [
                ['role' => 'developer', 'content' => $instructions],
                ['role' => 'user', 'content' => $input],
            ],
            'text' => ['format' => ['type' => 'json_schema', 'name' => $name, 'strict' => true, 'schema' => $schema]],
            'max_output_tokens' => $maxOutput,
            'background' => true,
            'store' => true,
            'service_tier' => 'default',
        ];
        if (preg_match('/^(gpt-[5-9]|o[134])/', $model) === 1 && !str_contains($model, 'chat')) {
            $payload['reasoning'] = ['effort' => 'low'];
        }
        return $payload;
    }

    /** @return array{status:int,json:array<string,mixed>,sent:bool} */
    public function create(#[\SensitiveParameter] string $key, array $payload): array
    {
        return $this->send($key, 'POST', '/responses', (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return array{status:int,json:array<string,mixed>,sent:bool} */
    public function retrieve(#[\SensitiveParameter] string $key, string $id): array
    {
        return $this->send($key, 'GET', '/responses/' . rawurlencode($id), null);
    }

    public static function imageRequest(string $model, string $prompt, ?string $size = null, ?string $quality = null): array
    {
        return [
            'model' => $model,
            'prompt' => $prompt,
            'n' => 1,
            'size' => $size ?? self::IMAGE_SIZE,
            'quality' => $quality ?? self::IMAGE_QUALITY,
            'output_format' => 'jpeg',
        ];
    }

    /** Image generation is synchronous, so it gets a longer timeout. @return array{status:int,json:array<string,mixed>,sent:bool} */
    public function image(#[\SensitiveParameter] string $key, array $payload): array
    {
        return $this->send($key, 'POST', '/images/generations', (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 150);
    }

    /** @return array{status:int,json:array<string,mixed>,sent:bool} */
    private function send(#[\SensitiveParameter] string $key, string $method, string $path, ?string $body, int $timeout = self::TIMEOUT): array
    {
        $url = $this->baseUrl . $path;
        if ($this->transport !== null) {
            $r = ($this->transport)($method, $path, $body === null ? null : json_decode($body, true), $key);
            return ['status' => (int) $r[0], 'json' => is_array($r[1] ?? null) ? $r[1] : [], 'sent' => $r[2] ?? true];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $this->isMock() ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($raw === false) {
            // DNS, connect and TLS handshake failures happen before the request is sent.
            return ['status' => 0, 'json' => [], 'sent' => !in_array($errno, [6, 7, 35, 60], true)];
        }
        $json = json_decode((string) $raw, true);
        return ['status' => $status, 'json' => is_array($json) ? $json : [], 'sent' => true];
    }

    /** @return array<string, mixed> */
    public static function output(array $response): array
    {
        $text = null;
        foreach (is_array($response['output'] ?? null) ? $response['output'] : [] as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'message' || ($item['phase'] ?? '') === 'commentary') {
                continue;
            }
            $parts = '';
            foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $part) {
                if (($part['type'] ?? '') === 'refusal') {
                    throw new \UnexpectedValueException('OpenAI declined to write this.');
                }
                if (($part['type'] ?? '') === 'output_text' && is_string($part['text'] ?? null)) {
                    $parts .= $part['text'];
                }
            }
            if ($parts !== '') {
                $text = $parts;
            }
        }
        $json = $text === null ? null : json_decode($text, true);
        if (!is_array($json)) {
            throw new \UnexpectedValueException('OpenAI did not return readable structured output.');
        }
        return $json;
    }

    public static function errorMessage(int $status, array $json): string
    {
        $code = $json['error']['code'] ?? $json['error']['type'] ?? '';
        return match (true) {
            $code === 'insufficient_quota' => 'The OpenAI account has no credit left.',
            $status === 401 => 'OpenAI rejected the saved API key.',
            $status === 403 => 'The saved OpenAI key is not allowed to use this model.',
            $status === 404 || $code === 'model_not_found' => 'OpenAI does not recognise the chosen model for this account.',
            $status === 429 => 'OpenAI is rate limiting this account.',
            $status === 400 => 'OpenAI refused the request' . (is_string($json['error']['param'] ?? null) && preg_match('/^[a-z_.\[\]0-9]{1,40}$/', $json['error']['param']) === 1 ? ' because of ' . $json['error']['param'] : '') . '.',
            $status === 0 => 'OpenAI could not be reached from this server.',
            default => 'OpenAI answered with HTTP ' . $status . '.',
        };
    }
}
