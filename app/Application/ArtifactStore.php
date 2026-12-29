<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;

/** Content-addressed private files for finished episodes and branding. */
final class ArtifactStore
{
    public function __construct(private readonly Database $db, private readonly FileStore $store)
    {
    }

    public function put(string $kind, string $ext, string $mime, string $bytes, array $meta = [], ?int $durationMs = null, ?string $inputHash = null): int
    {
        $sha = hash('sha256', $bytes);
        $relative = $this->store->kindArtifactRelative($kind, $sha, $ext);
        $this->store->writeAtomic($relative, $bytes);
        $pdo = $this->db->pdo();
        $existing = $pdo->prepare('SELECT id FROM artifacts WHERE relative_path = ?');
        $existing->execute([$relative]);
        $id = $existing->fetchColumn();
        if ($id !== false) {
            $pdo->prepare("UPDATE artifacts SET status = 'ready' WHERE id = ?")->execute([$id]);
            return (int) $id;
        }
        $now = $this->db->now();
        $pdo->prepare("INSERT INTO artifacts (kind, relative_path, mime, byte_size, sha256, input_hash, duration_ms, meta_json, status, created_at, validated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'ready', ?, ?)")
            ->execute([$kind, $relative, $mime, strlen($bytes), $sha, $inputHash, $durationMs, json_encode($meta + ['live' => true], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $now, $now]);
        return (int) $pdo->lastInsertId();
    }

    /** @param list<string> $kinds */
    public function find(int $id, array $kinds): ?array
    {
        $stmt = $this->db->pdo()->prepare("SELECT * FROM artifacts WHERE id = ? AND status = 'ready'");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false || !in_array($row['kind'], $kinds, true)) {
            return null;
        }
        $row['path'] = $this->store->resolve((string) $row['relative_path']);
        $row['meta'] = json_decode((string) ($row['meta_json'] ?? '{}'), true) ?: [];
        return is_file($row['path']) && filesize($row['path']) === (int) $row['byte_size'] ? $row : null;
    }

    /** @param list<string> $kinds */
    public function bytes(int $id, array $kinds): ?string
    {
        $row = $this->find($id, $kinds);
        if ($row === null) {
            return null;
        }
        $bytes = (string) file_get_contents($row['path']);
        return hash('sha256', $bytes) === $row['sha256'] ? $bytes : null;
    }
}
