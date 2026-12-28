<?php

declare(strict_types=1);

namespace MorningBrief;

final class Env
{
    /**
     * Load KEY=VALUE lines into the process environment.
     * Existing non-empty values are left unchanged.
     */
    public static function loadFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if ($key === '' || !preg_match('/^[A-Z_][A-Z0-9_]*$/', $key)) {
                continue;
            }
            $value = trim($value);
            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"'))
                || (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }
            $current = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
            if ($current !== false && $current !== null && $current !== '') {
                continue;
            }
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    public static function loadAppFiles(string $root): void
    {
        $explicit = getenv('MB_ENV_FILE');
        if (is_string($explicit) && $explicit !== '') {
            self::loadFile($explicit);
            return;
        }
        self::loadFile($root . '/config/env');
        self::loadFile($root . '/.env');
    }
}
