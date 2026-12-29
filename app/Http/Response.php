<?php

declare(strict_types=1);

namespace MorningBrief\Http;

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly ?string $file = null,
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** @param array<string, mixed> $payload */
    public static function json(array $payload, int $status = 200): self
    {
        return new self($status, json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}', ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function redirect(string $location, int $status = 303): self
    {
        return new self($status, '', ['Location' => $location]);
    }

    public static function text(string $body, string $type, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => $type]);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->file !== null) {
            $this->sendFile();
            return;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $this->body;
        }
    }

    /** A stored media file with validators, answering 304 when the client copy is current. */
    public static function media(Request $request, string $path, string $mime, string $sha, string $createdAt, string $cache = 'private, max-age=3600'): self
    {
        $etag = '"' . $sha . '"';
        $modified = gmdate('D, d M Y H:i:s', (int) strtotime($createdAt . ' UTC')) . ' GMT';
        $headers = ['Content-Type' => $mime, 'ETag' => $etag, 'Last-Modified' => $modified, 'Cache-Control' => $cache, 'X-Content-Type-Options' => 'nosniff'];
        if ($request->header('If-None-Match') === $etag) {
            return new self(304, '', $headers);
        }
        return new self(200, '', $headers, $path);
    }

    /** @return array{0:int,1:int}|false|null Null for the whole file, false when unsatisfiable. */
    public static function range(?string $header, int $size): array|false|null
    {
        if ($header === null || preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] === '') {
            $tail = (int) $m[2];
            return $tail === 0 || $size === 0 ? false : [max(0, $size - $tail), $size - 1];
        }
        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        return $start >= $size || $start > $end ? false : [$start, $end];
    }

    private function sendFile(): void
    {
        $path = $this->file;
        if ($path === null || !is_file($path)) {
            http_response_code(404);
            return;
        }
        $size = filesize($path) ?: 0;
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . $size);
        $range = $_SERVER['HTTP_RANGE'] ?? null;
        $span = self::range(is_string($range) ? $range : null, $size);
        if ($span === null) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
                readfile($path);
            }
            return;
        }
        if ($span === false) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            header('Content-Length: 0');
            return;
        }
        [$start, $end] = $span;
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        header('Content-Length: ' . ($end - $start + 1));
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
            return;
        }
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return;
        }
        fseek($fh, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($fh)) {
            $chunk = fread($fh, min(8192, $remaining));
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($fh);
    }
}
