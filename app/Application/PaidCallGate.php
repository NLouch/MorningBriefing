<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Setup\Providers;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;

/**
 * The single check every paid provider call must pass. Anything unknown is refused.
 * Spend is settled costs plus outstanding reservations from the append-only cost ledger.
 */
final class PaidCallGate
{
    public function __construct(
        private readonly Database $db,
        private readonly SetupService $setup,
        private readonly AdapterFactory $adapters,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{allowed:bool,reasons:array<string,string>,estimate_micros:?int,warning:bool,pricing_version:?string}
     */
    public function check(string $role, ?int $runId = null, ?int $proposedMicros = null): array
    {
        return $this->evaluate($role, $runId, $proposedMicros, false);
    }

    /** Readiness preview for the setup pages, ignoring the current adapter mode. It never authorises a call. */
    public function dryRun(string $role): array
    {
        return $this->evaluate($role, null, null, true);
    }

    /**
     * Checks and atomically reserves the estimated cost. Later paid stages call this before contacting a provider.
     *
     * @return array{allowed:bool,reasons:array<string,string>,estimate_micros:?int,warning:bool,pricing_version:?string,request_id?:int}
     */
    public function reserve(string $role, int $runId, string $requestKey, ?int $proposedMicros = null): array
    {
        $pdo = $this->db->pdo();
        $key = hash('sha256', $role . ':' . $requestKey);
        $pdo->beginTransaction();
        try {
            $pdo->query('SELECT id FROM budgets ORDER BY id FOR UPDATE')->fetchAll();
            $dup = $pdo->prepare('SELECT id FROM provider_requests WHERE request_key = ?');
            $dup->execute([$key]);
            if ($dup->fetchColumn() !== false) {
                $pdo->rollBack();
                return ['allowed' => false, 'reasons' => ['duplicate_request' => 'This paid call was already reserved.'], 'estimate_micros' => null, 'warning' => false, 'pricing_version' => null];
            }
            $decision = $this->check($role, $runId, $proposedMicros);
            if (!$decision['allowed']) {
                $pdo->rollBack();
                return $decision;
            }
            $now = $this->clock->nowUtc()->format('Y-m-d H:i:s.u');
            $cost = (int) $decision['estimate_micros'];
            $pdo->prepare('INSERT INTO provider_requests (run_id, provider_profile_id, request_key, input_hash, status, predicted_cost_micros, currency, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$runId, $this->setup->profileId($role), $key, $key, 'reserved', $cost, 'GBP', $now]);
            $id = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO cost_ledger (provider_request_id, run_id, entry_type, money_micros, currency, gbp_micros, fx_rate_text, pricing_version, occurred_at, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $runId, 'reserve', $cost, 'GBP', $cost, '1', $decision['pricing_version'], $now, 'Reserved for ' . $role]);
            $pdo->commit();
            return $decision + ['request_id' => $id];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{committed:int,reserved:int} */
    public function spend(?int $runId = null): array
    {
        $where = $runId === null ? 'occurred_at >= ?' : 'run_id = ?';
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN entry_type IN ('settle', 'adjust') THEN gbp_micros ELSE 0 END), 0) AS committed,
                    COALESCE(SUM(CASE WHEN entry_type = 'reserve' THEN gbp_micros WHEN entry_type = 'release' THEN -gbp_micros ELSE 0 END), 0) AS reserved
             FROM cost_ledger WHERE {$where}"
        );
        $stmt->execute([$runId ?? $this->monthStartUtc()]);
        $row = $stmt->fetch();
        return ['committed' => (int) $row['committed'], 'reserved' => max(0, (int) $row['reserved'])];
    }

    private function monthStartUtc(): string
    {
        return $this->clock->nowIn('Europe/London')->modify('first day of this month')->setTime(0, 0)
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** @return array{allowed:bool,reasons:array<string,string>,estimate_micros:?int,warning:bool,pricing_version:?string} */
    private function evaluate(string $role, ?int $runId, ?int $proposedMicros, bool $dryRun): array
    {
        $def = Providers::ROLES[$role] ?? null;
        if ($def === null || !$def['paid']) {
            return ['allowed' => false, 'reasons' => ['unknown_provider' => 'This is not a paid provider.'], 'estimate_micros' => null, 'warning' => false, 'pricing_version' => null];
        }
        $reasons = [];
        if (!$dryRun && $this->adapters->useFixtures()) {
            $reasons['fixture_mode'] = 'The app is in fixture mode.';
        }
        if ($runId !== null) {
            $stmt = $this->db->pdo()->prepare('SELECT feed_mode FROM runs WHERE id = ?');
            $stmt->execute([$runId]);
            $mode = $stmt->fetchColumn();
            if ($mode !== FeedMode::STANDARD) {
                $reasons['run_mode'] = 'Fixture and live-feed runs never make paid calls.';
            }
        } elseif (!$dryRun) {
            $reasons['run_missing'] = 'A paid call must belong to a run.';
        }
        foreach ($this->setup->missing($role) as $code => $label) {
            $reasons[$code] = 'Missing: ' . $label . '.';
        }
        $price = $this->setup->price($role);
        $estimate = $price === null ? null : (int) $price['estimate_micros'];
        if ($estimate !== null && $proposedMicros !== null) {
            $estimate = max($estimate, $proposedMicros);
        }
        $warning = false;
        foreach ($this->setup->budgets() as $scope => $budget) {
            $label = $scope === 'monthly' ? 'monthly' : 'per-run';
            if ($budget['limit'] === null) {
                $reasons[$scope . '_budget'] = 'No ' . $label . ' spending limit is set.';
                continue;
            }
            if ($estimate === null) {
                continue;
            }
            $spend = $scope === 'monthly' ? $this->spend() : ($runId === null ? ['committed' => 0, 'reserved' => 0] : $this->spend($runId));
            if (Money::wouldExceed($budget['limit'], $spend['committed'], $spend['reserved'], $estimate)) {
                $reasons[$scope . '_exceeded'] = 'This call would go over the ' . $label . ' limit of ' . Money::gbpFromMicros($budget['limit']) . '.';
            }
            $after = $spend['committed'] + $spend['reserved'] + $estimate;
            if ($after * 100 >= $budget['limit'] * $budget['warning_pct']) {
                $warning = true;
            }
        }
        return [
            'allowed' => $reasons === [],
            'reasons' => $reasons,
            'estimate_micros' => $estimate,
            'warning' => $warning,
            'pricing_version' => $price['pricing_version'] ?? null,
        ];
    }
}
