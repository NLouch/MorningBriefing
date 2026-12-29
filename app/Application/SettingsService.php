<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Database;
use PDO;

final class SettingsService
{
    public function __construct(
        private readonly Database $db,
        /** @var array<string, mixed> */
        private readonly array $defaults,
    ) {
    }

    public function seedIfEmpty(): void
    {
        $pdo = $this->db->pdo();
        $count = (int) $pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn();
        if ($count > 0) {
            return;
        }
        $now = $this->db->now();
        foreach ($this->defaults as $key => $value) {
            if (in_array($key, ['topics', 'exclusions', 'providers', 'schema_version'], true)) {
                continue;
            }
            $stmt = $pdo->prepare('INSERT INTO settings (`key`, typed_value, schema_version, updated_at) VALUES (?, ?, ?, ?)');
            $stmt->execute([$key, json_encode($value, JSON_UNESCAPED_SLASHES), 1, $now]);
        }
        $this->snapshot(null);

        $pos = 0;
        foreach ($this->defaults['topics'] as $topic) {
            $stmt = $pdo->prepare('INSERT INTO topics (slug, name, description, priority, daily_policy, default_depth, position, enabled, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)');
            $stmt->execute([
                $topic['slug'], $topic['name'], $topic['name'], $topic['priority'], $topic['daily_policy'], 'standard', $pos++, $now, $now,
            ]);
        }
        foreach ($this->defaults['exclusions'] as $rule) {
            $stmt = $pdo->prepare('INSERT INTO exclusion_rules (scope, pattern, match_type, reason, enabled, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)');
            $stmt->execute([$rule['scope'], $rule['pattern'], $rule['match_type'], $rule['reason'], $now, $now]);
        }
        $schedule = $this->defaults['schedule'];
        $stmt = $pdo->prepare('INSERT INTO schedules (name, enabled, timezone, rules_json, start_local, target_local, cutoff_local, late_policy, version, created_at, updated_at) VALUES (?, 1, ?, ?, ?, ?, ?, ?, 1, ?, ?)');
        $stmt->execute([
            'Standard daily',
            $schedule['timezone'],
            json_encode($schedule, JSON_UNESCAPED_SLASHES),
            $schedule['start_local'],
            $schedule['target_local'],
            $schedule['cutoff_local'],
            $schedule['late_policy'],
            $now,
            $now,
        ]);
        foreach ($this->defaults['providers'] as $provider) {
            $stmt = $pdo->prepare('INSERT INTO provider_profiles (kind, adapter_key, model, credential_ref, enabled, created_at, updated_at) VALUES (?, ?, ?, ?, 0, ?, ?)');
            $stmt->execute([$provider['kind'], $provider['adapter_key'], $provider['model'], strtoupper($provider['adapter_key']) . '_API_KEY', $now, $now]);
        }
        $budget = $this->defaults['budget'];
        $stmt = $pdo->prepare('INSERT INTO budgets (scope, currency, limit_micros, warning_pct, hard_stop, effective_from, enabled) VALUES (?, ?, ?, ?, 1, ?, 1)');
        $stmt->execute(['monthly', 'GBP', $budget['monthly_limit_micros'], $budget['warning_pct'], $now]);
        $stmt->execute(['run', 'GBP', $budget['run_limit_micros'], $budget['warning_pct'], $now]);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $rows = $this->db->pdo()->query('SELECT `key`, typed_value FROM settings')->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[$row['key']] = json_decode((string) $row['typed_value'], true);
        }
        return $out + $this->defaults;
    }

    public function get(string $key): mixed
    {
        $stmt = $this->db->pdo()->prepare('SELECT typed_value FROM settings WHERE `key` = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        if ($value === false) {
            return $this->defaults[$key] ?? null;
        }
        return json_decode((string) $value, true);
    }

    public function put(string $key, mixed $value, ?int $userId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO settings (`key`, typed_value, schema_version, updated_at, updated_by)
             VALUES (?, ?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE typed_value = VALUES(typed_value), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)'
        );
        $stmt->execute([$key, json_encode($value, JSON_UNESCAPED_SLASHES), $this->db->now(), $userId]);
        $this->snapshot($userId);
    }

    public function latestVersionId(): ?int
    {
        $id = $this->db->pdo()->query('SELECT id FROM setting_versions ORDER BY version_no DESC LIMIT 1')->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function snapshot(?int $userId): void
    {
        $pdo = $this->db->pdo();
        $config = $this->all();
        $json = json_encode($config, JSON_UNESCAPED_SLASHES);
        $next = (int) $pdo->query('SELECT COALESCE(MAX(version_no), 0) + 1 FROM setting_versions')->fetchColumn();
        $stmt = $pdo->prepare('INSERT INTO setting_versions (config_json, config_hash, version_no, created_at, created_by) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$json, hash('sha256', (string) $json), $next, $this->db->now(), $userId]);
    }

    /** @return list<array<string, mixed>> */
    public function topics(): array
    {
        return $this->db->pdo()->query('SELECT * FROM topics ORDER BY position, id')->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function sources(): array
    {
        return $this->db->pdo()->query('SELECT * FROM sources ORDER BY id')->fetchAll();
    }

    /** @return array<int, list<int>> Topic ids mapped to each source id. */
    public function sourceTopics(): array
    {
        $map = [];
        foreach ($this->db->pdo()->query('SELECT source_id, topic_id FROM source_topics ORDER BY source_id, topic_id')->fetchAll() as $row) {
            $map[(int) $row['source_id']][] = (int) $row['topic_id'];
        }
        return $map;
    }

    /** @param list<int> $topicIds */
    public function setSourceTopics(int $sourceId, array $topicIds): void
    {
        $known = array_map('intval', array_column($this->topics(), 'id'));
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM source_topics WHERE source_id = ?')->execute([$sourceId]);
        $insert = $pdo->prepare('INSERT INTO source_topics (source_id, topic_id, weight) VALUES (?, ?, 1)');
        foreach (array_unique(array_intersect(array_map('intval', $topicIds), $known)) as $topicId) {
            $insert->execute([$sourceId, $topicId]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function exclusions(): array
    {
        return $this->db->pdo()->query('SELECT * FROM exclusion_rules ORDER BY id')->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function schedule(): ?array
    {
        $row = $this->db->pdo()->query('SELECT * FROM schedules ORDER BY id LIMIT 1')->fetch();
        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $fields */
    public function updateTopic(int $id, array $fields): void
    {
        $this->db->pdo()->prepare(
            'UPDATE topics SET name = ?, priority = ?, daily_policy = ?, include_terms_json = ?, enabled = ?, updated_at = ? WHERE id = ?'
        )->execute([
            $fields['name'],
            $fields['priority'],
            $fields['daily_policy'],
            json_encode($fields['include_terms'], JSON_UNESCAPED_SLASHES),
            $fields['enabled'],
            $this->db->now(),
            $id,
        ]);
    }

    public function moveTopic(int $id, string $direction): void
    {
        $topics = $this->topics();
        $index = null;
        foreach ($topics as $i => $topic) {
            if ((int) $topic['id'] === $id) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            return;
        }
        $swap = $direction === 'up' ? $index - 1 : $index + 1;
        if (!isset($topics[$swap])) {
            return;
        }
        $now = $this->db->now();
        $this->db->pdo()->prepare('UPDATE topics SET position = ?, updated_at = ? WHERE id = ?')->execute([(int) $topics[$swap]['position'], $now, $topics[$index]['id']]);
        $this->db->pdo()->prepare('UPDATE topics SET position = ?, updated_at = ? WHERE id = ?')->execute([(int) $topics[$index]['position'], $now, $topics[$swap]['id']]);
    }

    public function sourceUrlExists(string $canonical): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM sources WHERE normalized_url = ?');
        $stmt->execute([$canonical]);
        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $fields */
    public function updateSchedule(array $fields, ?int $userId): void
    {
        $schedule = $this->schedule();
        if ($schedule === null) {
            return;
        }
        $now = $this->db->now();
        $this->db->pdo()->prepare(
            'UPDATE schedules SET start_local = ?, cutoff_local = ?, target_local = ?, late_policy = ?, version = version + 1, updated_at = ? WHERE id = ?'
        )->execute([$fields['start_local'], $fields['cutoff_local'], $fields['target_local'], $fields['late_policy'], $now, $schedule['id']]);
        $current = $this->get('schedule') ?? [];
        $current['start_local'] = $fields['start_local'];
        $current['cutoff_local'] = $fields['cutoff_local'];
        $current['target_local'] = $fields['target_local'];
        $current['late_policy'] = $fields['late_policy'];
        $current['paused'] = $fields['paused'];
        $this->put('schedule', $current, $userId);
    }
}
