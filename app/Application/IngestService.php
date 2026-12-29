<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Editorial\ArticleWindow;
use MorningBrief\Domain\Editorial\CanonicalUrl;
use MorningBrief\Domain\Editorial\Exclusions;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;

final class IngestService
{
    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly AdapterFactory $adapters,
        private readonly Clock $clock,
        private readonly ArticleWindow $window = new ArticleWindow(),
        private readonly CanonicalUrl $canonical = new CanonicalUrl(),
        private readonly Exclusions $exclusions = new Exclusions(),
    ) {
    }

    /**
     * @param array<string, mixed> $unit
     * @return array{state:string,progress:array<string,mixed>}
     */
    public function ingest(array $unit): array
    {
        $sources = array_values(array_filter($this->settings->sources(), static fn (array $s): bool => (int) $s['enabled'] === 1));
        if ($sources === []) {
            return ['state' => 'succeeded', 'progress' => ['sources' => 0, 'note' => 'No enabled feeds. Paid or scraped sources stay off until added.']];
        }

        $edition = $this->editionForRun((int) $unit['run_id']);
        $lookback = $this->settings->get('lookback') ?? [];
        $window = $this->window->resolve(
            new \DateTimeImmutable((string) $edition['cutoff_at'], new \DateTimeZone('UTC')),
            $this->lastSuccessfulCutoff(),
            (int) ($lookback['first_run_hours'] ?? 24),
            (int) ($lookback['catch_up_cap_hours'] ?? 72),
        );
        $rules = $this->settings->exclusions();
        $adapter = $this->adapters->feed();
        $saved = 0;
        $rejected = 0;
        $failed = 0;
        $fixture = $this->adapters->useFixtures();

        foreach ($sources as $source) {
            $started = hrtime(true);
            $result = $adapter->execute([
                'url' => $source['normalized_url'],
                'etag' => $source['etag'],
                'last_modified' => $source['last_modified'],
                'fixture_anchor' => $window['cutoff']->format('Y-m-d H:i:s'),
            ], hash('sha256', 'feed:' . $source['id'] . ':' . $unit['run_id']));
            $elapsed = (int) ((hrtime(true) - $started) / 1_000_000);
            $status = (int) ($result->data['status'] ?? ($result->ok ? 200 : 0));
            $this->recordIngest((int) $unit['run_id'], (int) $source['id'], (string) $source['normalized_url'], $status, $elapsed, $result->errorCode, [
                'items' => count($result->data['items'] ?? []),
                'fixture' => $fixture,
            ]);
            $this->markSource((int) $source['id'], $result->ok, $result->data);

            if (!$result->ok) {
                $failed++;
                continue;
            }
            if (!empty($result->data['not_modified'])) {
                continue;
            }
            foreach ($result->data['items'] as $item) {
                $outcome = $this->storeItem((int) $unit['run_id'], $source, $item, $rules, $window);
                if ($outcome === 'saved') {
                    $saved++;
                } elseif ($outcome === 'rejected') {
                    $rejected++;
                }
            }
        }

        $note = $fixture
            ? 'Fixture ingest used labelled synthetic feeds. These items are not a published edition.'
            : 'Enabled feeds were fetched. A broken feed did not block the others.';
        return ['state' => 'succeeded', 'progress' => [
            'articles' => $saved,
            'rejected' => $rejected,
            'failed_sources' => $failed,
            'sources' => count($sources),
            'window_start' => $window['start']->format('Y-m-d H:i:s.u'),
            'cutoff_at' => $window['cutoff']->format('Y-m-d H:i:s.u'),
            'fixture' => $fixture,
            'note' => $note,
        ]];
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $item
     * @param list<array<string, mixed>> $rules
     * @param array{start:\DateTimeImmutable,cutoff:\DateTimeImmutable} $window
     */
    private function storeItem(int $runId, array $source, array $item, array $rules, array $window): string
    {
        if (($item['url'] ?? '') === '' || ($item['title'] ?? '') === '') {
            $this->reject($runId, (int) $source['id'], 'malformed', null, null, null);
            return 'rejected';
        }
        $blocked = $this->exclusions->evaluate($item['title'] . ' ' . ($item['summary'] ?? ''), $rules);
        try {
            $url = $this->canonical->normalise((string) $item['url']);
            $hash = $this->canonical->hash((string) $item['url']);
        } catch (\Throwable) {
            $this->reject($runId, (int) $source['id'], 'malformed', null, null, (string) $item['title']);
            return 'rejected';
        }
        if ($blocked['blocked']) {
            $scope = $this->scopeFor($item['title'] . ' ' . ($item['summary'] ?? ''), $rules);
            $this->reject($runId, (int) $source['id'], 'hard_exclusion', $scope, $hash, (string) $item['title']);
            return 'rejected';
        }
        $now = $this->clock->nowUtc();
        if ($this->adapters->useFixtures() && $now < $window['cutoff']) {
            // Fixture feeds are dated from the cutoff, so an early run is judged as if the cutoff had arrived.
            $now = $window['cutoff'];
        }
        $dates = $this->window->classify(
            isset($item['published_at']) ? (is_string($item['published_at']) ? $item['published_at'] : null) : null,
            $window['start'],
            $window['cutoff'],
            $now,
        );
        if (!$dates['accepted']) {
            $this->reject($runId, (int) $source['id'], (string) $dates['reason'], null, $hash, (string) $item['title']);
            return 'rejected';
        }
        $fingerprint = hash('sha256', mb_strtolower($item['title'] . '|' . ($item['summary'] ?? '')));
        $meta = [
            'guid' => $item['guid'] ?? null,
            'date_unverified' => $dates['date_unverified'],
            'fixture' => $this->adapters->useFixtures(),
        ];
        $ins = $this->db->pdo()->prepare(
            'INSERT IGNORE INTO articles (source_id, canonical_url, url_hash, original_url, title, publisher, author, language, published_at, retrieved_at, fingerprint, allowed_excerpt, metadata_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $source['id'], $url, $hash, $item['url'], $item['title'], $source['publisher'],
            $item['author'] ?? null, $item['language'] ?? null,
            $dates['date_unverified'] ? null : $item['published_at'],
            $this->db->now(), $fingerprint, $item['summary'] ?? null,
            json_encode($meta, JSON_UNESCAPED_SLASHES),
        ]);
        if ($ins->rowCount() > 0) {
            return 'saved';
        }
        if ($this->adapters->useFixtures() && !$dates['date_unverified']) {
            $this->db->pdo()->prepare(
                'UPDATE articles SET published_at = ?, retrieved_at = ? WHERE url_hash = ?'
            )->execute([$item['published_at'], $this->db->now(), $hash]);
        }
        return 'duplicate';
    }

    /** @param array<string, mixed> $data */
    private function markSource(int $sourceId, bool $ok, array $data): void
    {
        $now = $this->db->now();
        if ($ok) {
            $this->db->pdo()->prepare(
                'UPDATE sources SET last_fetch_at = ?, last_success_at = ?, health = ?, etag = COALESCE(?, etag), last_modified = COALESCE(?, last_modified), updated_at = ? WHERE id = ?'
            )->execute([$now, $now, !empty($data['not_modified']) ? 'not_modified' : 'ok', $data['etag'] ?? null, $data['last_modified'] ?? null, $now, $sourceId]);
            return;
        }
        $this->db->pdo()->prepare('UPDATE sources SET last_fetch_at = ?, health = ?, updated_at = ? WHERE id = ?')
            ->execute([$now, 'error', $now, $sourceId]);
    }

    private function reject(int $runId, int $sourceId, string $reason, ?string $scope, ?string $hash, ?string $title): void
    {
        $redacted = $title;
        if ($scope === 'spoiler') {
            $redacted = '[redacted]';
        } elseif (is_string($redacted)) {
            $redacted = mb_substr($redacted, 0, 160);
        }
        $this->db->pdo()->prepare(
            'INSERT INTO ingest_rejections (run_id, source_id, reason, scope, url_hash, title_redacted, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$runId, $sourceId, $reason, $scope, $hash, $redacted, $this->db->now()]);
    }

    /** @param list<array<string, mixed>> $rules */
    private function scopeFor(string $haystack, array $rules): ?string
    {
        $text = mb_strtolower($haystack);
        foreach ($rules as $rule) {
            if (isset($rule['enabled']) && !(int) $rule['enabled']) {
                continue;
            }
            if (str_contains($text, mb_strtolower((string) $rule['pattern']))) {
                return (string) $rule['scope'];
            }
        }
        return 'exclusion';
    }

    /** @param array<string, mixed> $counts */
    private function recordIngest(int $runId, int $sourceId, string $url, int $status, int $elapsed, ?string $error, array $counts): void
    {
        $host = parse_url($url, PHP_URL_HOST) ?: 'source';
        $this->db->pdo()->prepare(
            'INSERT INTO ingest_events (run_id, source_id, kind, query_or_url_redacted, response_status, counts_json, elapsed_ms, error_code, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$runId, $sourceId, 'feed', $host, $status, json_encode($counts, JSON_UNESCAPED_SLASHES), $elapsed, $error, $this->db->now()]);
    }

    /** @return array<string, mixed> */
    private function editionForRun(int $runId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT e.* FROM editions e JOIN runs r ON r.edition_id = e.id WHERE r.id = ?');
        $stmt->execute([$runId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new \RuntimeException('Edition missing for ingest.');
        }
        return $row;
    }

    private function lastSuccessfulCutoff(): ?\DateTimeImmutable
    {
        $value = $this->db->pdo()->query(
            "SELECT e.cutoff_at FROM editions e
             JOIN episodes p ON p.edition_id = e.id
             WHERE p.status = 'published' AND e.edition_type = 'standard'
             ORDER BY p.published_at DESC LIMIT 1"
        )->fetchColumn();
        if ($value === false || $value === null) {
            return null;
        }
        return new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }

    /**
     * Preview a feed without storing articles.
     *
     * @return array{ok:bool,items:list<array<string,mixed>>,error:?string,fixture:bool}
     */
    public function preview(string $url): array
    {
        $result = $this->adapters->feed()->execute([
            'url' => $url,
            'fixture_anchor' => $this->clock->nowUtc()->format('Y-m-d H:i:s'),
        ], hash('sha256', 'preview:' . $url));
        if (!$result->ok) {
            return ['ok' => false, 'items' => [], 'error' => $result->errorMessage ?? 'Feed preview failed.', 'fixture' => $this->adapters->useFixtures()];
        }
        return [
            'ok' => true,
            'items' => $result->data['items'] ?? [],
            'error' => null,
            'fixture' => $this->adapters->useFixtures() || !empty($result->data['fixture']),
        ];
    }
}
