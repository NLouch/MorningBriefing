<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;

/** Figures for the newsroom dashboard charts. */
final class DashboardStats
{
    private const DAYS = 30;
    private const KINDS = ['llm' => 'Research and script', 'tts' => 'Voices', 'assembler' => 'Mastering', 'image' => 'Cover art'];

    public function __construct(private readonly Database $db, private readonly Clock $clock)
    {
    }

    public function build(array $budgets, array $spend): array
    {
        $pdo = $this->db->pdo();
        $london = new \DateTimeZone('Europe/London');
        $utc = new \DateTimeZone('UTC');
        $today = $this->clock->nowIn('Europe/London')->setTime(0, 0);
        $first = $today->modify('-' . (self::DAYS - 1) . ' days');
        $since = $first->setTimezone($utc)->format('Y-m-d H:i:s');
        $day = static fn (string $at): string => (new \DateTimeImmutable($at, $utc))->setTimezone($london)->format('Y-m-d');
        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $d = $first->modify('+' . $i . ' days');
            $days[$d->format('Y-m-d')] = ['label' => $d->format('j M'), 'spend' => 0, 'runs' => 0, 'failed' => 0];
        }

        $ledger = $pdo->prepare("SELECT c.occurred_at, c.gbp_micros, p.kind FROM cost_ledger c LEFT JOIN provider_requests r ON r.id = c.provider_request_id LEFT JOIN provider_profiles p ON p.id = r.provider_profile_id WHERE c.entry_type IN ('settle', 'adjust') AND c.occurred_at >= ?");
        $ledger->execute([$since]);
        $kinds = [];
        while ($row = $ledger->fetch()) {
            $k = $day((string) $row['occurred_at']);
            if (isset($days[$k])) {
                $days[$k]['spend'] += (int) $row['gbp_micros'];
            }
            $label = self::KINDS[(string) $row['kind']] ?? 'Other';
            $kinds[$label] = ($kinds[$label] ?? 0) + (int) $row['gbp_micros'];
        }
        $kinds = array_filter($kinds, static fn (int $m): bool => $m > 0);
        arsort($kinds);

        $runs = $pdo->prepare('SELECT created_at, state FROM runs WHERE created_at >= ?');
        $runs->execute([$since]);
        while ($row = $runs->fetch()) {
            $k = $day((string) $row['created_at']);
            if (isset($days[$k])) {
                $days[$k]['runs']++;
                if (in_array($row['state'], ['failed', 'paused_budget'], true)) {
                    $days[$k]['failed']++;
                }
            }
        }

        $recent = $pdo->query("SELECT r.id, r.public_id, r.state, r.current_stage, r.mode, r.feed_mode, r.created_at, e.local_date, a.state AS auto_state, a.name AS auto_name, f.state AS finish_state,
            (SELECT COALESCE(SUM(c.gbp_micros), 0) FROM cost_ledger c WHERE c.run_id = r.id AND c.entry_type IN ('settle', 'adjust')) AS cost
            FROM runs r JOIN editions e ON e.id = r.edition_id LEFT JOIN automatic_runs a ON a.run_id = r.id LEFT JOIN live_finishes f ON f.run_id = r.id
            ORDER BY r.id DESC LIMIT 12")->fetchAll();
        foreach ($recent as &$r) {
            $r['outcome'] = match (true) {
                $r['finish_state'] === 'published' => 'published',
                $r['auto_state'] !== null => (string) $r['auto_state'],
                $r['finish_state'] === 'ready' => 'ready',
                default => (string) $r['state'],
            };
        }
        unset($r);

        $episodes = array_reverse($pdo->query("SELECT e.title, e.duration_ms, e.public_id, ed.local_date FROM episodes e JOIN editions ed ON ed.id = e.edition_id WHERE e.status = 'published' ORDER BY ed.local_date DESC, e.id DESC LIMIT 14")->fetchAll());
        $durations = array_map(static fn (array $e): int => (int) $e['duration_ms'], $episodes);

        $feeds = 0;
        foreach ($pdo->query('SELECT normalized_url FROM sources WHERE enabled = 1')->fetchAll(\PDO::FETCH_COLUMN) as $u) {
            $feeds += FeedMode::isFixtureHost((string) $u) ? 0 : 1;
        }

        $gbp = static fn (int $m): float => round($m / 1_000_000, 2);
        $costed = array_reverse(array_values(array_filter($recent, static fn (array $r): bool => (int) $r['cost'] > 0)));
        $monthly = $budgets['monthly']['limit'];
        $used = $spend['committed'] + $spend['reserved'];

        return [
            'recent' => $recent,
            'feeds' => $feeds,
            'topics' => (int) $pdo->query('SELECT COUNT(*) FROM topics WHERE enabled = 1')->fetchColumn(),
            'stories' => (int) $pdo->query('SELECT COUNT(*) FROM stories WHERE last_reported_at IS NOT NULL')->fetchColumn(),
            'runs_30' => array_sum(array_column($days, 'runs')),
            'spend_30' => array_sum(array_column($days, 'spend')),
            'avg_duration' => $durations === [] ? null : (int) round(array_sum($durations) / count($durations)),
            'monthly' => $monthly,
            'per_run' => $budgets['run']['limit'],
            'used' => $used,
            'reserved' => $spend['reserved'],
            'pct' => $monthly ? (int) round($used * 100 / $monthly) : null,
            'charts' => [
                'spend' => ['labels' => array_column($days, 'label'), 'values' => array_map($gbp, array_column($days, 'spend'))],
                'kinds' => ['labels' => array_keys($kinds), 'values' => array_map($gbp, array_values($kinds))],
                'budget' => $monthly ? ['labels' => ['Spent', 'Reserved', 'Remaining'], 'values' => [$gbp($spend['committed']), $gbp($spend['reserved']), $gbp(max(0, $monthly - $used))]] : null,
                'runs' => ['labels' => array_column($days, 'label'), 'values' => array_column($days, 'runs'), 'failed' => array_column($days, 'failed')],
                'durations' => ['labels' => array_map(static fn (array $e): string => (new \DateTimeImmutable((string) $e['local_date']))->format('j M'), $episodes), 'values' => array_map(static fn (int $ms): float => round($ms / 60000, 1), $durations)],
                'costs' => ['labels' => array_map(static fn (array $r): string => (new \DateTimeImmutable((string) $r['local_date']))->format('j M'), $costed), 'values' => array_map(static fn (array $r): float => $gbp((int) $r['cost']), $costed), 'limit' => $budgets['run']['limit'] ? $gbp($budgets['run']['limit']) : null],
            ],
        ];
    }
}
