<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Cipher;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;

final class HealthService
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
        private readonly Database $db,
        private readonly FileStore $store,
        private readonly AdapterFactory $adapters,
    ) {
    }

    /** @return array<string, mixed> */
    public function check(): array
    {
        $checks = [];
        $checks['php'] = [
            'ok' => version_compare(PHP_VERSION, '8.3.0', '>='),
            'detail' => PHP_VERSION,
        ];
        $cipher = new Cipher();
        $checks['extensions'] = [
            'ok' => extension_loaded('pdo_mysql') && $cipher->available() && (extension_loaded('gd') || extension_loaded('imagick')),
            'detail' => 'pdo_mysql, openssl or sodium, gd/imagick',
        ];
        $runtime = PHP_SAPI === 'cli' ? 'CLI' : 'web';
        $checks['encryption'] = [
            'ok' => $cipher->available(),
            'detail' => $runtime . ' PHP ' . PHP_VERSION . ' (' . PHP_SAPI . ') · ' . str_replace(', ', ' · ', $cipher->describe()),
        ];
        try {
            $this->db->pdo()->query('SELECT 1');
            $checks['database'] = ['ok' => true, 'detail' => 'connected'];
        } catch (\Throwable $e) {
            $checks['database'] = ['ok' => false, 'detail' => 'unavailable'];
        }
        $free = @disk_free_space($this->store->root());
        $total = @disk_total_space($this->store->root());
        $pct = ($free && $total) ? (int) round(($free / $total) * 100) : null;
        $checks['disk'] = ['ok' => $pct === null || $pct >= 20, 'detail' => $pct === null ? 'unknown' : $pct . '% free'];
        $checks['https_url'] = ['ok' => str_starts_with((string) $this->config['url'], 'https://') || ($this->config['env'] ?? '') !== 'production', 'detail' => $this->config['url']];
        $checks['images'] = [
            'ok' => \MorningBrief\Domain\Artwork\EpisodeCover::available(),
            'detail' => \MorningBrief\Domain\Artwork\EpisodeCover::available() ? 'GD with FreeType is available for cover art.' : 'GD with FreeType is missing. Covers use the plain fallback.',
        ];
        $mastered = (int) $this->db->pdo()->query("SELECT COUNT(*) FROM artifacts WHERE kind = 'episode_master'")->fetchColumn();
        $checks['assembly'] = [
            'ok' => $mastered > 0,
            'detail' => $mastered > 0 ? 'CloudConvert has mastered audio for this app.' : 'Unverified. CloudConvert mastering has not completed a job yet.',
        ];
        $checks['adapters'] = $this->adapters->status();
        $checks['auto_publish'] = ['ok' => true, 'detail' => 'disabled'];
        $ok = true;
        foreach (['php', 'extensions', 'database'] as $key) {
            $ok = $ok && !empty($checks[$key]['ok']);
        }
        $this->db->pdo()->prepare('INSERT INTO health_events (check_name, result, details_redacted_json, checked_at) VALUES (?, ?, ?, ?)')
            ->execute(['health', $ok ? 'pass' : 'fail', json_encode(['php' => PHP_VERSION, 'assembly' => 'unverified']), $this->db->now()]);
        return ['ok' => $ok, 'checks' => $checks];
    }
}
