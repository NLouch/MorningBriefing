<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

final class Logger
{
    public function __construct(private readonly string $directory)
    {
        if (!is_dir($directory)) {
            mkdir($directory, 0750, true);
        }
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $event, array $context = []): void
    {
        $redacted = $this->redact($context);
        $line = json_encode([
            'ts' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('c'),
            'level' => $level,
            'event' => $event,
            'context' => $redacted,
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents($this->directory . '/app.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    /** @param array<string, mixed> $context @return array<string, mixed> */
    public function redact(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            $lower = strtolower((string) $key);
            if (preg_match('/secret|password|token|authorization|api[_-]?key|cookie/', $lower)) {
                $out[$key] = '[redacted]';
                continue;
            }
            if (is_string($value)) {
                $out[$key] = preg_replace('#/podcast/[A-Za-z0-9_-]{16,}#', '/podcast/[redacted]', $value) ?? $value;
                continue;
            }
            if (is_array($value)) {
                $out[$key] = $this->redact($value);
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }
}
