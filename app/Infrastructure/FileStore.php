<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

final class FileStore
{
    public function __construct(private readonly string $root)
    {
        foreach (['work', 'artifacts', 'manifests', 'logs', 'backups'] as $dir) {
            $path = $this->root . '/' . $dir;
            if (!is_dir($path)) {
                mkdir($path, 0750, true);
            }
        }
    }

    public function root(): string
    {
        return $this->root;
    }

    public function resolve(string $relative): string
    {
        $relative = str_replace('\\', '/', $relative);
        if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/')) {
            throw new \RuntimeException('Invalid storage path.');
        }
        $full = $this->root . '/' . $relative;
        $realRoot = realpath($this->root);
        if ($realRoot === false) {
            throw new \RuntimeException('Storage root is missing.');
        }
        $parent = realpath(dirname($full)) ?: dirname($full);
        if (!str_starts_with($parent, $realRoot)) {
            throw new \RuntimeException('Storage path escaped the private root.');
        }
        if (is_link($full)) {
            throw new \RuntimeException('Symlinks are not allowed in storage.');
        }
        return $full;
    }

    public function writeAtomic(string $relative, string $bytes): string
    {
        $target = $this->resolve($relative);
        $dir = dirname($target);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $tmp = $target . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $bytes) === false) {
            throw new \RuntimeException('Unable to write temporary artifact.');
        }
        if (!rename($tmp, $target)) {
            @unlink($tmp);
            throw new \RuntimeException('Unable to commit artifact.');
        }
        return $target;
    }

    public function artifactRelative(string $sha256, string $ext): string
    {
        return 'artifacts/' . substr($sha256, 0, 2) . '/' . $sha256 . '.' . ltrim($ext, '.');
    }

    /** Content-addressed path scoped to one kind, so identical bytes of another kind never share a row. */
    public function kindArtifactRelative(string $kind, string $sha256, string $ext): string
    {
        return 'artifacts/' . substr($sha256, 0, 2) . '/' . $sha256 . '.' . $kind . '.' . ltrim($ext, '.');
    }
}
