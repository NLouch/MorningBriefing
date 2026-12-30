<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Security\SsrfGuard;
use MorningBrief\Domain\Setup\ElevenLabsError;
use MorningBrief\Domain\Setup\Providers;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Http\ProviderHttp;

/**
 * Lists the voices in the owner's ElevenLabs account. Listing is a free read.
 * Results are cached briefly so opening setup does not call ElevenLabs every time.
 */
final class ElevenLabsVoiceCatalog
{
    public const TTL_SECONDS = 600;
    public const PAGE_SIZE = 100;
    public const MAX_PAGES = 20;
    public const LIVE_ORIGIN = 'https://api.elevenlabs.io';

    public function __construct(
        private readonly SetupService $setup,
        private readonly ProviderHttp $http,
        private readonly string $origin,
        private readonly string $cacheFile,
        private readonly Clock $clock,
        #[\SensitiveParameter] private readonly string $appKey,
        private readonly bool $mock = false,
        private readonly SsrfGuard $ssrf = new SsrfGuard(),
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(SetupService $setup, Clock $clock, array $config): self
    {
        $cache = rtrim((string) $config['paths']['storage'], '/') . '/work/elevenlabs-voices.json';
        $appKey = (string) ($config['key'] ?? '');
        $mock = ProviderHttp::mockUrl($config, 'elevenlabs');
        if ($mock !== null) {
            return new self($setup, new ProviderHttp(null, true), self::originFromMock($mock), $cache, $clock, $appKey, true);
        }
        if (($config['env'] ?? '') === 'test') {
            $blocked = new ProviderHttp(static fn (): array => ['status' => 0, 'body' => '', 'sent' => false]);
            return new self($setup, $blocked, self::LIVE_ORIGIN, $cache, $clock, $appKey);
        }
        return new self($setup, new ProviderHttp(), self::LIVE_ORIGIN, $cache, $clock, $appKey);
    }

    public static function originFromMock(string $mock): string
    {
        return (string) preg_replace('#/v1$#', '', rtrim($mock, '/'));
    }

    public function clear(): void
    {
        if (is_file($this->cacheFile)) {
            unlink($this->cacheFile);
        }
    }

    /**
     * @return array{ok:bool,voices:list<array{id:string,name:string,category:string,labels:array<string,string>,detail:string}>,message:?string,cached:bool,fetched_at:?string,fallback:bool}
     */
    public function list(bool $refresh = false): array
    {
        $key = $this->setup->credential('elevenlabs');
        if ($key === null) {
            return $this->result(false, [], 'Save the ElevenLabs API key first so this page can load the voices in your account. You can also paste a voice ID.', false, null, true);
        }
        if (!$refresh) {
            $cached = $this->readCache($key);
            if ($cached !== null) {
                return $this->result(true, $cached['voices'], null, true, $cached['fetched_at'], false);
            }
        }
        try {
            $voices = $this->fetchAll($key);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            if ($message === '' || str_contains(strtolower($message), strtolower($key)) || $e instanceof \InvalidArgumentException) {
                $message = 'Could not reach ElevenLabs from this server.';
            }
            return $this->result(false, [], $message . ' You can paste a voice ID instead.', false, null, true);
        }
        $fetched = $this->clock->nowUtc()->format('Y-m-d H:i:s');
        $this->writeCache($key, $voices, $fetched);
        return $this->result(true, $voices, null, false, $fetched, false);
    }

    /**
     * @return list<array{id:string,name:string,category:string,labels:array<string,string>,detail:string}>
     */
    public static function voicesFromBody(string $body): array
    {
        $json = json_decode($body, true);
        if (!is_array($json) || !is_array($json['voices'] ?? null)) {
            throw new \RuntimeException('ElevenLabs returned a voice list that could not be read.');
        }
        $out = [];
        $seen = [];
        foreach ($json['voices'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['voice_id'] ?? ''));
            if ($id === '' || !Providers::validId($id) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $name = self::cleanText((string) ($row['name'] ?? ''), 80);
            $category = self::cleanText((string) ($row['category'] ?? ''), 40);
            $labels = self::labels($row['labels'] ?? null);
            $out[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : $id,
                'category' => $category,
                'labels' => $labels,
                'detail' => self::detail($category, $labels),
            ];
        }
        return $out;
    }

    public static function pageState(string $body): array
    {
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return ['has_more' => false, 'next_page_token' => null];
        }
        $token = $json['next_page_token'] ?? null;
        $token = is_string($token) && $token !== '' ? $token : null;
        return ['has_more' => !empty($json['has_more']) && $token !== null, 'next_page_token' => $token];
    }

    /**
     * @return list<array{id:string,name:string,category:string,labels:array<string,string>,detail:string}>
     */
    private function fetchAll(#[\SensitiveParameter] string $key): array
    {
        $headers = ['xi-api-key' => $key, 'Accept' => 'application/json'];
        $voices = [];
        $seen = [];
        $token = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $query = 'page_size=' . self::PAGE_SIZE . '&include_total_count=false';
            if ($token !== null) {
                $query .= '&next_page_token=' . rawurlencode($token);
            }
            $url = $this->origin . '/v2/voices?' . $query;
            if (!$this->mock) {
                $this->ssrf->assertPublicHttpUrl($url);
            }
            $response = $this->http->call('GET', $url, $headers, null, 12, 2_000_000);
            $status = (int) $response['status'];
            $body = (string) $response['body'];
            if ($status < 200 || $status >= 300) {
                throw new \RuntimeException($this->failureMessage($status, $body, $key));
            }
            foreach (self::voicesFromBody($body) as $voice) {
                if (isset($seen[$voice['id']])) {
                    continue;
                }
                $seen[$voice['id']] = true;
                $voices[] = $voice;
            }
            $state = self::pageState($body);
            if (!$state['has_more']) {
                return $voices;
            }
            $token = $state['next_page_token'];
        }
        return $voices;
    }

    private function failureMessage(int $status, string $body, #[\SensitiveParameter] string $key): string
    {
        if ($status === 0) {
            return 'Could not reach ElevenLabs from this server.';
        }
        $error = ElevenLabsError::parse($body);
        $message = $error->message($status, $key);
        if ($message !== null) {
            return $message;
        }
        if ($status === 401 || $status === 403) {
            return 'ElevenLabs refused access. Check whether the key has an IP allowlist that leaves out this server.';
        }
        if ($status === 429) {
            return 'ElevenLabs is rate limiting this account. Try again later.';
        }
        return 'ElevenLabs answered with HTTP ' . $status . '.';
    }

    /** @return array{voices:list<array{id:string,name:string,category:string,labels:array<string,string>,detail:string}>,fetched_at:string}|null */
    private function readCache(#[\SensitiveParameter] string $key): ?array
    {
        if (!is_file($this->cacheFile)) {
            return null;
        }
        $json = json_decode((string) file_get_contents($this->cacheFile), true);
        if (!is_array($json) || !is_array($json['voices'] ?? null) || !is_string($json['fetched_at'] ?? null) || !is_string($json['fingerprint'] ?? null)) {
            return null;
        }
        if (!hash_equals($json['fingerprint'], $this->fingerprint($key))) {
            return null;
        }
        $fetched = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $json['fetched_at'], new \DateTimeZone('UTC'));
        if ($fetched === false) {
            return null;
        }
        $age = $this->clock->nowUtc()->getTimestamp() - $fetched->getTimestamp();
        if ($age < 0 || $age > self::TTL_SECONDS) {
            return null;
        }
        $voices = [];
        foreach ($json['voices'] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !Providers::validId($row['id'])) {
                continue;
            }
            $labels = [];
            if (is_array($row['labels'] ?? null)) {
                foreach ($row['labels'] as $label => $value) {
                    if (is_string($label) && is_string($value)) {
                        $labels[$label] = $value;
                    }
                }
            }
            $voices[] = [
                'id' => $row['id'],
                'name' => self::cleanText((string) ($row['name'] ?? $row['id']), 80) ?: $row['id'],
                'category' => self::cleanText((string) ($row['category'] ?? ''), 40),
                'labels' => $labels,
                'detail' => self::cleanText((string) ($row['detail'] ?? ''), 200),
            ];
        }
        return ['voices' => $voices, 'fetched_at' => $json['fetched_at']];
    }

    /** @param list<array{id:string,name:string,category:string,labels:array<string,string>,detail:string}> $voices */
    private function writeCache(#[\SensitiveParameter] string $key, array $voices, string $fetched): void
    {
        $dir = dirname($this->cacheFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $payload = json_encode([
            'fingerprint' => $this->fingerprint($key),
            'fetched_at' => $fetched,
            'voices' => $voices,
        ], JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return;
        }
        $tmp = $this->cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $payload, LOCK_EX);
        chmod($tmp, 0600);
        rename($tmp, $this->cacheFile);
        chmod($this->cacheFile, 0600);
    }

    private function fingerprint(#[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', $key, $this->appKey);
    }

    /** @return array<string, string> */
    private static function labels(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $name => $value) {
            if (!is_string($name) || !is_string($value) || preg_match('/^[a-z0-9_]{1,40}$/', $name) !== 1) {
                continue;
            }
            $clean = self::cleanText($value, 80);
            if ($clean === '') {
                continue;
            }
            $out[$name] = $clean;
            if (count($out) >= 12) {
                break;
            }
        }
        return $out;
    }

    /** @param array<string, string> $labels */
    private static function detail(string $category, array $labels): string
    {
        $parts = [];
        if ($category !== '') {
            $parts[] = $category;
        }
        foreach (['accent', 'gender', 'age', 'language', 'use_case', 'description'] as $key) {
            if (($labels[$key] ?? '') !== '') {
                $parts[] = $labels[$key];
            }
        }
        return implode(' · ', $parts);
    }

    private static function cleanText(string $value, int $max): string
    {
        $value = trim(preg_replace('/[\x00-\x1f\x7f]/', '', $value) ?? '');
        return mb_substr($value, 0, $max);
    }

    /**
     * @param list<array{id:string,name:string,category:string,labels:array<string,string>,detail:string}> $voices
     * @return array{ok:bool,voices:list<array{id:string,name:string,category:string,labels:array<string,string>,detail:string}>,message:?string,cached:bool,fetched_at:?string,fallback:bool}
     */
    private function result(bool $ok, array $voices, ?string $message, bool $cached, ?string $fetched, bool $fallback): array
    {
        return [
            'ok' => $ok,
            'voices' => $voices,
            'message' => $message,
            'cached' => $cached,
            'fetched_at' => $fetched,
            'fallback' => $fallback,
        ];
    }
}
