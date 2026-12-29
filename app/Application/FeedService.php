<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Package\PodcastFeed;
use MorningBrief\Infrastructure\Database;

final class FeedService
{
    public function __construct(
        private readonly Database $db,
        private readonly string $appUrl,
        private readonly ?SettingsService $settings = null,
        private readonly ?EpisodeService $episodes = null,
    ) {
    }

    /** @return array{token:string,hash:string} */
    public function issue(string $label = 'Private feed'): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->db->pdo()->prepare('INSERT INTO feed_tokens (label, token_hash, scopes_json, issued_at) VALUES (?, ?, ?, ?)')
            ->execute([$label, hash('sha256', $token), json_encode(['feed', 'media']), $this->db->now()]);
        return ['token' => $token, 'hash' => hash('sha256', $token)];
    }

    public function tokenValid(string $token): bool
    {
        if ($token === '' || strlen($token) < 32) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('SELECT id FROM feed_tokens WHERE token_hash = ? AND revoked_at IS NULL');
        $stmt->execute([hash('sha256', $token)]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            return false;
        }
        $this->db->pdo()->prepare('UPDATE feed_tokens SET last_used_at = ? WHERE id = ?')->execute([$this->db->now(), $id]);
        return true;
    }

    public function activeTokenMeta(): ?array
    {
        $row = $this->db->pdo()->query('SELECT id, label, issued_at, revoked_at, last_used_at FROM feed_tokens WHERE revoked_at IS NULL ORDER BY id DESC LIMIT 1')->fetch();
        return $row === false ? null : $row;
    }

    public function revokeAll(): int
    {
        $stmt = $this->db->pdo()->prepare('UPDATE feed_tokens SET revoked_at = ? WHERE revoked_at IS NULL');
        $stmt->execute([$this->db->now()]);
        return $stmt->rowCount();
    }

    public function rss(string $token): string
    {
        $programme = $this->settings?->get('programme') ?? [];
        return PodcastFeed::build($this->appUrl, $token, (array) $programme, $this->episodes?->feedItems() ?? []);
    }

    public function url(string $token): string
    {
        return $this->appUrl . '/podcast/' . $token . '/feed.xml';
    }

    /** Checks the feed that would be served now. @return array{items:int,problems:list<string>} */
    public function test(): array
    {
        $items = $this->episodes?->feedItems() ?? [];
        $problems = PodcastFeed::problems($this->rss('check'), $this->appUrl);
        foreach ($items as $item) {
            foreach (['audio.mp3', $item['art'], 'chapters.json', 'transcript.vtt'] as $kind) {
                if ($this->episodes->media($item['public_id'], $kind) === null) {
                    $problems[] = '"' . $item['title'] . '" is missing ' . $kind . '.';
                }
            }
        }
        return ['items' => count($items), 'problems' => $problems];
    }
}
