<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Adapters\AdapterFactory;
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
        $checks['extensions'] = [
            'ok' => extension_loaded('pdo_mysql') && extension_loaded('sodium') && (extension_loaded('gd') || extension_loaded('imagick')),
            'detail' => 'pdo_mysql, sodium, gd/imagick',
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
        $checks['assembly'] = [
            'ok' => false,
            'detail' => 'Unverified. On-host FFmpeg is not planned. CloudConvert/Transloadit need a real test job.',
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
