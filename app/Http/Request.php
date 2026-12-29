<?php

declare(strict_types=1);

namespace MorningBrief\Http;

final class Request
{
    /** @param array<string, string> $route */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $server,
        public readonly array $cookies,
        public readonly array $route = [],
        public readonly string $rawBody = '',
        public readonly array $files = [],
    ) {
    }

    public static function fromGlobals(string $basePath): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $base = rtrim($basePath, '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base)) ?: '/';
        }
        if ($path === '') {
            $path = '/';
        }
        $raw = file_get_contents('php://input') ?: '';
        $post = $_POST;
        if ($post === [] && str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $post = $decoded;
            }
        }
        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $_GET,
            $post,
            $_SERVER,
            $_COOKIE,
            [],
            $raw,
            $_FILES
        );
    }

    public function withRoute(array $route): self
    {
        return new self($this->method, $this->path, $this->query, $this->post, $this->server, $this->cookies, $route, $this->rawBody, $this->files);
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function wantsJson(): bool
    {
        $accept = (string) ($this->server['HTTP_ACCEPT'] ?? '');
        return str_starts_with($this->path, '/api/') || str_contains($accept, 'application/json');
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($this->server[$key]) ? (string) $this->server[$key] : null;
    }
}
