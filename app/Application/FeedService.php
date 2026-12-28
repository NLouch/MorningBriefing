<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Database;

final class FeedService
{
    public function __construct(
        private readonly Database $db,
        private readonly string $appUrl,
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

    public function rss(string $token): string
    {
        $episodes = $this->db->pdo()->query("SELECT * FROM episodes WHERE status = 'published' ORDER BY published_at DESC")->fetchAll();
        $programme = 'The Morning Brief';
        $items = '';
        foreach ($episodes as $episode) {
            $guid = htmlspecialchars((string) $episode['guid'], ENT_XML1);
            $title = htmlspecialchars((string) $episode['title'], ENT_XML1);
            $link = htmlspecialchars($this->appUrl . '/episodes/' . $episode['public_id'], ENT_XML1);
            $desc = htmlspecialchars((string) ($episode['summary'] ?? ''), ENT_XML1);
            $pub = $episode['published_at'] ? gmdate(DATE_RSS, strtotime((string) $episode['published_at'] . ' UTC')) : gmdate(DATE_RSS);
            $enclosure = htmlspecialchars($this->appUrl . '/podcast/' . $token . '/media/' . $episode['public_id'] . '/audio', ENT_XML1);
            $items .= "<item><title>{$title}</title><guid isPermaLink=\"false\">{$guid}</guid><link>{$link}</link><description>{$desc}</description><pubDate>{$pub}</pubDate><enclosure url=\"{$enclosure}\" length=\"0\" type=\"audio/mpeg\"/></item>";
        }
        $self = htmlspecialchars($this->appUrl . '/podcast/' . $token . '/feed.xml', ENT_XML1);
        $now = gmdate(DATE_RSS);
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:atom="http://www.w3.org/2005/Atom">
<channel>
<title>{$programme}</title>
<link>{$this->appUrl}/</link>
<description>Private daily news programme. Synthetic narration.</description>
<language>en-GB</language>
<lastBuildDate>{$now}</lastBuildDate>
<atom:link href="{$self}" rel="self" type="application/rss+xml"/>
{$items}
</channel>
</rss>
XML;
    }
}
