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
        return $this->reserveWith($role, $runId, $requestKey, $proposedMicros, null);
    }

    /** Readiness preview for confirming the deal filter on a live-feed run. It never authorises a call. */
    public function previewDealFilter(int $runId, int $micros): array
    {
        return $this->evaluate('research', $runId, $micros, false, 'filter');
    }

    /** Reserves one sized classification call of a deal filter the owner has confirmed for this run. */
    public function reserveDealFilter(int $runId, int $filterId, string $requestKey, int $micros): array
    {
        return $this->reserveWith('research', $runId, $requestKey, $micros, $filterId, 'filter');
    }

    private function reserveWith(string $role, int $runId, string $requestKey, ?int $proposedMicros, ?int $draftId, bool|string $audio = false): array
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
            $decision = $draftId === null
                ? $this->check($role, $runId, $proposedMicros)
                : $this->checkDraft($role, $runId, $draftId, (int) $proposedMicros, $audio);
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

    /**
     * Readiness preview for confirming live research and a script on a live-feed run. It never authorises a call.
     *
     * @return array{allowed:bool,reasons:array<string,string>,estimate_micros:?int,warning:bool,pricing_version:?string}
     */
    public function previewLiveDraft(string $role, int $runId, int $micros): array
    {
        return $this->evaluate($role, $runId, $micros, false, true);
    }

    /** Reserves one sized call of a live draft the owner has confirmed for this run. */
    public function reserveLiveDraft(string $role, int $runId, int $draftId, string $requestKey, int $micros): array
    {
        return $this->reserveWith($role, $runId, $requestKey, $micros, $draftId);
    }

    /** Readiness preview for confirming voice samples or review audio on a live-feed run. It never authorises a call. */
    public function previewLiveAudio(int $runId, int $micros): array
    {
        return $this->evaluate('tts', $runId, $micros, false, 'audio');
    }

    /** Reserves one sized speech call of audio the owner has confirmed for this run. */
    public function reserveLiveAudio(int $runId, int $audioId, string $requestKey, int $micros): array
    {
        return $this->reserveWith('tts', $runId, $requestKey, $micros, $audioId, true);
    }

    /** Readiness preview for confirming mastering or cover art on a live-feed run. It never authorises a call. */
    public function previewFinish(string $role, int $runId, int $micros): array
    {
        return $this->evaluate($role, $runId, $micros, false, 'finish');
    }

    /** Reserves one sized mastering or image call of an episode finish the owner has confirmed. */
    public function reserveFinish(string $role, int $runId, int $finishId, string $requestKey, int $micros): array
    {
        return $this->reserveWith($role, $runId, $requestKey, $micros, $finishId, 'finish');
    }

    private function checkDraft(string $role, int $runId, int $draftId, int $micros, bool|string $audio): array
    {
        $table = $audio === 'finish' ? 'live_finishes' : ($audio === 'filter' ? 'deal_filters' : ($audio ? 'live_audio' : 'live_drafts'));
        $stmt = $this->db->pdo()->prepare("SELECT ceiling_micros, spent_before_micros FROM {$table} WHERE id = ? AND run_id = ? AND state = 'active' FOR UPDATE");
        $stmt->execute([$draftId, $runId]);
        $draft = $stmt->fetch();
        if ($draft === false && $audio === 'filter') {
            return ['allowed' => false, 'reasons' => ['filter_unconfirmed' => 'The deal filter was not confirmed for this run.'], 'estimate_micros' => null, 'warning' => false, 'pricing_version' => null];
        }
        if ($draft === false && $audio === 'finish') {
            return ['allowed' => false, 'reasons' => ['finish_unconfirmed' => 'Finishing was not confirmed for this run.'], 'estimate_micros' => null, 'warning' => false, 'pricing_version' => null];
        }
        if ($draft === false && $audio) {
            return ['allowed' => false, 'reasons' => ['audio_unconfirmed' => 'Audio was not confirmed for this run.'], 'estimate_micros' => null, 'warning' => false, 'pricing_version' => null];
        }
        if ($draft === false) {
            return ['allowed' => false, 'reasons' => ['draft_unconfirmed' => 'Live research and scripting were not confirmed for this run.'], 'estimate_micros' => null, 'warning' => false, 'pricing_version' => null];
        }
        $decision = $this->evaluate($role, $runId, $micros, false, $audio === 'finish' ? 'finish' : ($audio === 'filter' ? 'filter' : ($audio ? 'audio' : true)));
        $spend = $this->spend($runId);
        $used = $spend['committed'] + $spend['reserved'] - (int) $draft['spent_before_micros'];
        if ($micros < 1 || $used + $micros > (int) $draft['ceiling_micros']) {
            $decision['reasons']['draft_ceiling'] = $audio === 'finish' ? 'This call would go over the amount confirmed for finishing this episode.' : ($audio === 'filter' ? 'This call would go over the amount confirmed for this deal filter.' : ($audio ? 'This call would go over the amount confirmed for this audio.' : 'This call would go over the amount confirmed for this draft.'));
            $decision['allowed'] = false;
        }
        return $decision;
    }

    /** Replaces a reservation with the cost of the tokens actually used. */
    public function settle(int $requestId, int $actualMicros, array $usage, string $reason): void
    {
        $this->close($requestId, 'settled', max(0, $actualMicros), $usage, $reason);
    }

    /** Frees a reservation when it is known that nothing was billed. */
    public function release(int $requestId, string $reason): void
    {
        $this->close($requestId, 'released', null, [], $reason);
    }

    private function close(int $requestId, string $status, ?int $actual, array $usage, string $reason): void
    {
        $reason = mb_substr($reason, 0, 255);
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare("SELECT run_id, predicted_cost_micros, status FROM provider_requests WHERE id = ? FOR UPDATE");
            $stmt->execute([$requestId]);
            $row = $stmt->fetch();
            if ($row !== false && $row['status'] === 'reserved') {
                $now = $this->clock->nowUtc()->format('Y-m-d H:i:s.u');
                $version = $pdo->prepare("SELECT pricing_version, occurred_at FROM cost_ledger WHERE provider_request_id = ? AND entry_type = 'reserve' LIMIT 1");
                $version->execute([$requestId]);
                $reserved = $version->fetch();
                $entry = $pdo->prepare('INSERT INTO cost_ledger (provider_request_id, run_id, entry_type, money_micros, currency, gbp_micros, fx_rate_text, pricing_version, occurred_at, reason) VALUES (?, ?, ?, ?, \'GBP\', ?, \'1\', ?, ?, ?)');
                $cost = (int) $row['predicted_cost_micros'];
                $entry->execute([$requestId, $row['run_id'], 'release', $cost, $cost, $reserved['pricing_version'], $now, $actual === null ? $reason : 'Reservation released on settlement']);
                if ($actual !== null) {
                    $entry->execute([$requestId, $row['run_id'], 'settle', $actual, $actual, $reserved['pricing_version'], $now, $reason]);
                }
                $pdo->prepare('UPDATE provider_requests SET status = ?, actual_cost_micros = ?, usage_json = ?, settled_at = ?, attempts = 1 WHERE id = ?')
                    ->execute([$status, $actual ?? 0, json_encode($usage, JSON_UNESCAPED_SLASHES), $now, $requestId]);
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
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
    private function evaluate(string $role, ?int $runId, ?int $proposedMicros, bool $dryRun, bool|string $liveDraft = false): array
    {
        $def = Providers::ROLES[$role] ?? null;
        $allowedRoles = match ($liveDraft) { 'audio' => ['tts'], 'finish' => ['cloudconvert', 'image'], 'filter' => ['research'], default => ['research', 'script'] };
        if ($def === null || !$def['paid'] || ($liveDraft && !in_array($role, $allowedRoles, true))) {
            return ['allowed' => false, 'reasons' => ['unknown_provider' => 'This is not a paid provider.'], 'estimate_micros' => null, 'warning' => false, 'pricing_version' => null];
        }
        $reasons = [];
        if (!$dryRun && !$liveDraft && $this->adapters->useFixtures()) {
            $reasons['fixture_mode'] = 'The app is in fixture mode.';
        }
        if ($runId !== null) {
            $stmt = $this->db->pdo()->prepare('SELECT feed_mode, state, mode FROM runs WHERE id = ?');
            $stmt->execute([$runId]);
            $runRow = $stmt->fetch() ?: ['feed_mode' => false, 'state' => '', 'mode' => ''];
            $mode = $runRow['feed_mode'];
            if ($runRow['mode'] === 'automatic' && in_array($runRow['state'], ['cancelled', 'cancelling'], true)) {
                $reasons['run_cancelled'] = 'This run was cancelled.';
            }
            if ($liveDraft) {
                if ($mode !== FeedMode::LIVE_FEEDS) {
                    $reasons['run_mode'] = $liveDraft === 'filter' ? 'Only live-feed runs can use the deal filter.' : 'Only live-feed runs can make a confirmed live draft.';
                }
            } elseif ($mode !== FeedMode::STANDARD) {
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
        if ($estimate !== null && $proposedMicros !== null && $liveDraft) {
            $estimate = max(1, $proposedMicros);
        } elseif ($estimate !== null && $proposedMicros !== null) {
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
