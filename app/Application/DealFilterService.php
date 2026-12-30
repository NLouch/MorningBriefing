<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Pipeline\RunState;
use MorningBrief\Domain\Research\DealFilterContent;
use MorningBrief\Infrastructure\Adapters\OpenAiResponses;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Logger;
use MorningBrief\Infrastructure\Uuid;

/**
 * Optional paid classification of live-feed candidates as news or promotion.
 * Manual runs spend only after the owner confirms a quote. Automatic runs may
 * confirm only while automatic production is enabled. Results are cached per article.
 */
final class DealFilterService
{
    public const ITEMS_PER_CALL = 20;
    public const MAX_ATTEMPTS = 2;
    private const WAIT_LIMIT = 3600;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly SetupService $setup,
        private readonly PaidCallGate $gate,
        private readonly OpenAiResponses $openai,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly Logger $logger,
        private readonly string $appKey,
    ) {
    }

    /** @return array{enabled:bool,model:string} */
    public function settings(): array
    {
        $saved = $this->settings->get('deal_filter');
        $saved = is_array($saved) ? $saved : [];
        return [
            'enabled' => !empty($saved['enabled']),
            'model' => is_string($saved['model'] ?? null) ? $saved['model'] : '',
        ];
    }

    public function saveSettings(bool $enabled, string $model, int $userId): void
    {
        $model = trim($model);
        if ($model !== '' && preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $model) !== 1) {
            throw new \InvalidArgumentException('That model name is not valid.');
        }
        $this->settings->put('deal_filter', ['enabled' => $enabled, 'model' => $model], $userId);
        $this->audit->record($userId, 'deal_filter.settings', 'settings', 'deal_filter', ['enabled' => $enabled, 'model' => $model]);
    }

    public function saveSource(int $sourceId, string $mode, int $userId): void
    {
        if (!in_array($mode, ['inherit', 'on', 'off'], true)) {
            throw new \InvalidArgumentException('Choose whether this feed follows the global deal filter.');
        }
        $value = $mode === 'inherit' ? null : $mode;
        $this->db->pdo()->prepare('UPDATE sources SET deal_filter = ?, updated_at = ? WHERE id = ?')->execute([$value, $this->db->now(), $sourceId]);
        $this->audit->record($userId, 'deal_filter.source', 'source', (string) $sourceId, ['mode' => $mode]);
    }

    public function model(): string
    {
        $override = $this->settings()['model'];
        return $override !== '' ? $override : $this->setup->model('research');
    }

    public function forRun(int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM deal_filters WHERE run_id = ?');
        $stmt->execute([$runId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $row['plan'] = json_decode((string) $row['plan_json'], true) ?: [];
        return $row;
    }

    /** True when selection must wait for this run's deal filter. */
    public function waiting(int $runId): bool
    {
        $row = $this->forRun($runId);
        return $row !== null && !in_array($row['state'], ['done', 'skipped'], true);
    }

    /**
     * Prepares the filter for a live run that has reached selection.
     * Returns ready when selection may proceed, or wait when it must not.
     *
     * @param list<array<string, mixed>> $candidates Live articles selection would consider.
     */
    public function beforeSelect(int $runId, array $candidates): string
    {
        $existing = $this->forRun($runId);
        if ($existing !== null) {
            return in_array($existing['state'], ['done', 'skipped'], true) ? 'ready' : 'wait';
        }
        $modes = $this->sourceModes();
        $items = [];
        foreach ($candidates as $article) {
            $sourceId = (int) ($article['source_id'] ?? 0);
            if (!$this->applies($modes[$sourceId] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (int) $article['id'],
                'headline' => (string) $article['title'],
                'summary' => (string) ($article['allowed_excerpt'] ?? ''),
                'hash' => self::contentHash($article),
            ];
        }
        $now = $this->db->now();
        if ($items === []) {
            $this->db->pdo()->prepare("INSERT INTO deal_filters (run_id, round, state, plan_json, updated_at) VALUES (?, 1, 'skipped', ?, ?)")
                ->execute([$runId, self::json(['items' => []]), $now]);
            return 'ready';
        }
        $pending = [];
        foreach ($items as $item) {
            if (!$this->cached($item['id'], $item['hash'])) {
                $pending[] = $item;
            }
        }
        $state = $pending === [] ? 'done' : 'pending';
        $this->db->pdo()->prepare('INSERT INTO deal_filters (run_id, round, state, plan_json, updated_at) VALUES (?, 1, ?, ?, ?)')
            ->execute([$runId, $state, self::json(['items' => $items, 'pending' => array_column($pending, 'id'), 'model' => $this->model()]), $now]);
        return $state === 'done' ? 'ready' : 'wait';
    }

    /** @return array<int, string> article id => reason */
    public function promoMap(int $runId): array
    {
        $row = $this->forRun($runId);
        if ($row === null || $row['state'] !== 'done') {
            return [];
        }
        $out = [];
        foreach ($row['plan']['items'] ?? [] as $item) {
            $cached = $this->cached((int) $item['id'], (string) $item['hash']);
            if ($cached !== null && $cached['kind'] === 'promo') {
                $out[(int) $item['id']] = (string) $cached['reason'];
            }
        }
        return $out;
    }

    /** Builds the plan and its costs without contacting any provider. */
    public function quote(array $run): array
    {
        $runId = (int) $run['id'];
        $row = $this->forRun($runId);
        $reasons = [];
        if (!FeedMode::isLiveFeeds($run) || !in_array($run['state'], [RunState::RUNNING, RunState::QUEUED, RunState::WAITING_RETRY], true)) {
            $reasons[] = 'This run cannot start the deal filter.';
        }
        if ($row === null || !in_array($row['state'], ['pending', 'failed'], true)) {
            $reasons[] = 'The deal filter is not waiting for this run.';
        }
        $pending = $this->pendingItems($row);
        if ($pending === []) {
            $reasons[] = 'Every item for this run is already classified.';
        }
        $model = $this->model();
        $price = $this->setup->price('research');
        $priceRow = $price === null ? null : [
            'per_unit_micros' => (int) $price['per_unit_micros'],
            'quantity' => (int) $price['quantity'],
            'version' => (string) $price['pricing_version'],
        ];
        $calls = [];
        foreach (array_chunk($pending, self::ITEMS_PER_CALL) as $i => $batch) {
            $calls[] = $this->size($i, $batch, $priceRow);
        }
        $max = array_sum(array_column($calls, 'max_micros'));
        $typical = array_sum(array_column($calls, 'typical_micros'));
        $warning = false;
        if ($priceRow !== null && $max > 0) {
            $check = $this->gate->previewDealFilter($runId, $max);
            foreach ($check['reasons'] as $reason) {
                $reasons[] = str_replace('This call', 'This filter', $reason);
            }
            $warning = $check['warning'];
        } elseif ($priceRow === null) {
            $reasons[] = 'Missing: a research price.';
        }
        if ($model === '') {
            $reasons[] = 'Missing: a research model.';
        }
        $round = $row === null ? 1 : (int) $row['round'] + ($row['state'] === 'failed' ? 1 : 0);
        $reasons = array_values(array_unique($reasons));
        $token = hash_hmac('sha256', implode('|', [$run['public_id'], $round, json_encode([$pending, $calls, $model, $priceRow])]), $this->appKey);
        return [
            'allowed' => $reasons === [],
            'reasons' => $reasons,
            'items' => count($pending),
            'cached' => $row === null ? 0 : count($row['plan']['items'] ?? []) - count($pending),
            'calls' => $calls,
            'model' => $model,
            'price' => $priceRow,
            'round' => max(1, $round),
            'typical_micros' => $typical,
            'max_micros' => $max,
            'warning' => $warning,
            'token' => $token,
            'research_model' => $this->setup->model('research'),
        ];
    }

    /** @return array{ok:bool,error:?string} */
    public function confirm(array $run, int $userId, string $token): array
    {
        $runId = (int) $run['id'];
        $existing = $this->forRun($runId);
        if ($existing !== null && $existing['state'] === 'active') {
            return ['ok' => true, 'error' => null];
        }
        $quote = $this->quote($run);
        if (!$quote['allowed']) {
            return ['ok' => false, 'error' => implode(' ', $quote['reasons'])];
        }
        if (!hash_equals($quote['token'], $token)) {
            return ['ok' => false, 'error' => 'The estimate changed. Review the new estimate and confirm again.'];
        }
        $spend = $this->gate->spend($runId);
        $before = $spend['committed'] + $spend['reserved'];
        $plan = ($existing['plan'] ?? []) + [];
        $plan['calls'] = $quote['calls'];
        $plan['model'] = $quote['model'];
        $plan['price'] = $quote['price'];
        $plan['pending'] = array_column($this->pendingItems($existing), 'id');
        $stmt = $this->db->pdo()->prepare("UPDATE deal_filters SET round = ?, state = 'active', confirmed_by = ?, confirmed_at = ?, estimate_micros = ?, ceiling_micros = ?, spent_before_micros = ?, plan_json = ?, error_summary = NULL, updated_at = ? WHERE run_id = ? AND state IN ('pending', 'failed')");
        $stmt->execute([$quote['round'], $userId, $this->db->now(), $quote['typical_micros'], $quote['max_micros'], $before, self::json($plan), $this->db->now(), $runId]);
        if ($stmt->rowCount() === 1) {
            $this->db->pdo()->prepare('UPDATE runs SET error_code = NULL, error_summary = NULL WHERE id = ?')->execute([$runId]);
            $this->audit->record($userId, 'deal_filter.confirm', 'run', (string) $run['public_id'], [
                'round' => $quote['round'],
                'items' => $quote['items'],
                'estimate_micros' => $quote['typical_micros'],
                'ceiling_micros' => $quote['max_micros'],
                'model' => $quote['model'],
            ]);
        }
        return ['ok' => true, 'error' => null];
    }

    /** Makes at most one OpenAI request for this run's confirmed filter. */
    public function advance(array $run): array
    {
        $runId = (int) $run['id'];
        $row = $this->forRun($runId);
        if ($row === null || $row['state'] !== 'active' || !FeedMode::isLiveFeeds($run) || $run['state'] === RunState::CANCELLED) {
            return $this->progress($runId);
        }
        $pdo = $this->db->pdo();
        $token = Uuid::v4();
        $lease = $pdo->prepare("UPDATE deal_filters SET lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL 90 SECOND WHERE id = ? AND state = 'active' AND (lease_until IS NULL OR lease_until < UTC_TIMESTAMP(6))");
        $lease->execute([$token, $row['id']]);
        if ($lease->rowCount() !== 1) {
            return $this->progress($runId);
        }
        ignore_user_abort(true);
        @set_time_limit(60);
        try {
            $row = $this->forRun($runId);
            $this->step($row);
        } catch (\UnexpectedValueException $e) {
            $this->fail($row, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->log('error', 'deal_filter_failed', ['filter' => $row['id'], 'type' => $e::class]);
            $this->settleOpen($row, 'Deal filter stopped unexpectedly; the reserved amount is counted as spent.');
            $this->fail($row, 'The deal filter stopped unexpectedly. Any open reservation is counted as spent.');
        } finally {
            $pdo->prepare('UPDATE deal_filters SET lease_token = NULL, lease_until = NULL WHERE id = ? AND lease_token = ?')->execute([$row['id'], $token]);
        }
        return $this->progress($runId);
    }

    public function progress(int $runId): array
    {
        $row = $this->forRun($runId);
        if ($row === null) {
            return ['state' => 'none', 'done' => 0, 'total' => 0, 'label' => ''];
        }
        $batches = count(array_chunk($row['plan']['pending'] ?? [], self::ITEMS_PER_CALL));
        $done = $this->doneBatches((int) $row['id'], (int) $row['round']);
        $label = match ($row['state']) {
            'done' => 'Deal filter finished.',
            'skipped' => 'Deal filter was not needed for this run.',
            'failed' => (string) $row['error_summary'],
            'pending' => 'Waiting for you to review the deal filter cost.',
            default => 'Classifying items: part ' . min($batches, $done + 1) . ' of ' . max(1, $batches) . '.',
        };
        return ['state' => (string) $row['state'], 'done' => $done, 'total' => max(1, $batches), 'label' => $label];
    }

    public function view(array $run): array
    {
        $runId = (int) $run['id'];
        $row = $this->forRun($runId);
        $quote = null;
        if ($row !== null && in_array($row['state'], ['pending', 'failed'], true) && in_array($run['state'], ['queued', 'running', 'waiting_retry'], true)) {
            $quote = $this->quote($run);
        }
        return [
            'filter' => $row,
            'quote' => $quote,
            'progress' => $this->progress($runId),
            'filtered' => $row === null ? 0 : count($this->promoMap($runId)),
            'mock' => $this->openai->isMock(),
            'settings' => $this->settings(),
        ];
    }

    private function step(array $row): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM deal_filter_calls WHERE filter_id = ? AND round = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$row['id'], $row['round']]);
        $last = $stmt->fetch() ?: null;
        if ($last !== null && $last['state'] === 'sending') {
            $this->settleOpen($row, 'Outcome of the OpenAI request is unknown; the reserved amount is counted as spent.');
            throw new \UnexpectedValueException('The connection to OpenAI was interrupted while sending a request. Its reserved cost is counted as spent and it was not sent again.');
        }
        if ($last !== null && $last['state'] === 'waiting') {
            $this->poll($row, $last);
            return;
        }
        $batches = $this->plannedBatches($row);
        if ($this->pendingItems($row) === []) {
            $this->finishRun($row);
            return;
        }
        $next = null;
        foreach ($batches as $i => $batch) {
            $call = $this->db->pdo()->prepare('SELECT state, attempt FROM deal_filter_calls WHERE filter_id = ? AND round = ? AND batch = ? ORDER BY attempt DESC LIMIT 1');
            $call->execute([$row['id'], $row['round'], $i]);
            $found = $call->fetch();
            if ($found !== false && $found['state'] === 'done') {
                continue;
            }
            if ($found !== false && ($found['state'] !== 'retry' || (int) $found['attempt'] >= self::MAX_ATTEMPTS)) {
                throw new \UnexpectedValueException('The deal filter could not continue.');
            }
            $next = ['batch' => $i, 'items' => $batch, 'attempt' => $found === false ? 1 : (int) $found['attempt'] + 1, 'call' => $row['plan']['calls'][$i] ?? $this->size($i, $batch, $row['plan']['price'] ?? null)];
            break;
        }
        if ($next === null) {
            $this->finishRun($row);
            return;
        }
        $this->sendCall($row, $next);
    }

    private function sendCall(array $row, array $next): void
    {
        $model = (string) ($row['plan']['model'] ?? '');
        $price = $this->setup->price('research');
        if ($model === '' || $this->model() !== $model || $price === null || ($row['plan']['price']['version'] ?? '') !== $price['pricing_version']) {
            throw new \UnexpectedValueException('The model or price changed after you confirmed. Review the estimate again.');
        }
        $key = $this->setup->credential('openai');
        if ($key === null) {
            throw new \UnexpectedValueException('The OpenAI API key is missing.');
        }
        $ids = array_map(static fn (array $item): int => (int) $item['id'], $next['items']);
        $payload = OpenAiResponses::request($model, 'deal_filter', DealFilterContent::instructions(), DealFilterContent::input($next['items']), DealFilterContent::schema($ids), (int) $next['call']['max_output_tokens']);
        $requestKey = 'deal-filter:' . $row['id'] . ':' . $row['round'] . ':' . $next['batch'] . ':' . $next['attempt'];
        $reserved = $this->gate->reserveDealFilter((int) $row['run_id'], (int) $row['id'], $requestKey, (int) $next['call']['max_micros']);
        if (!$reserved['allowed']) {
            throw new \UnexpectedValueException('Stopped before the next paid call. ' . implode(' ', $reserved['reasons']));
        }
        $now = $this->db->now();
        $pdo = $this->db->pdo();
        try {
            $pdo->prepare("INSERT INTO deal_filter_calls (filter_id, round, batch, attempt, state, provider_request_id, max_output_tokens, created_at, updated_at) VALUES (?, ?, ?, ?, 'sending', ?, ?, ?, ?)")
                ->execute([$row['id'], $row['round'], $next['batch'], $next['attempt'], $reserved['request_id'], $next['call']['max_output_tokens'], $now, $now]);
        } catch (\Throwable $e) {
            $this->gate->release((int) $reserved['request_id'], 'Deal filter request was not sent.');
            throw $e;
        }
        $callId = (int) $pdo->lastInsertId();
        $result = $this->openai->create($key, $payload);
        $status = $result['status'];
        $id = $result['json']['id'] ?? null;
        $requestId = (int) $reserved['request_id'];
        if ($status >= 200 && $status < 300 && is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,120}$/', $id) === 1) {
            $pdo->prepare("UPDATE deal_filter_calls SET state = 'waiting', response_id = ?, updated_at = ? WHERE id = ?")->execute([$id, $this->db->now(), $callId]);
            $pdo->prepare('UPDATE provider_requests SET external_request_id = ? WHERE id = ?')->execute([$id, $requestId]);
            if (!in_array($result['json']['status'] ?? '', ['queued', 'in_progress', ''], true)) {
                $this->finishCall($row, $this->callRow($callId), $result['json'], $next['items']);
            }
            return;
        }
        $unbilled = !$result['sent'] || ($status >= 400 && $status < 500 && $status !== 408);
        $message = $status >= 200 && $status < 300 ? 'OpenAI returned no response ID.' : OpenAiResponses::errorMessage($status, $result['json']);
        if ($unbilled) {
            $this->gate->release($requestId, 'OpenAI deal filter was not billed: ' . $message);
            $retry = (!$result['sent'] || ($status === 429 && ($result['json']['error']['code'] ?? '') !== 'insufficient_quota')) && $next['attempt'] < self::MAX_ATTEMPTS;
            $this->setCall($callId, $retry ? 'retry' : 'failed');
            if ($retry) {
                return;
            }
            throw new \UnexpectedValueException($message . ' Nothing was charged for this call. No item was kept or dropped.');
        }
        $this->gate->settle($requestId, (int) $next['call']['max_micros'], ['assumed' => true], 'OpenAI deal filter outcome unknown; reservation counted as spent.');
        $this->setCall($callId, 'failed');
        throw new \UnexpectedValueException($message . ' The call may have been billed, so its reserved cost is counted as spent. No item was kept or dropped.');
    }

    private function poll(array $row, array $call): void
    {
        $key = $this->setup->credential('openai');
        $age = time() - (int) strtotime($call['created_at'] . ' UTC');
        if ($key === null) {
            $this->settleOpen($row, 'OpenAI key removed while a response was pending; reservation counted as spent.');
            throw new \UnexpectedValueException('The OpenAI API key was removed while a response was pending.');
        }
        $result = $this->openai->retrieve($key, (string) $call['response_id']);
        $response = $result['json'];
        if ($result['status'] === 200 && in_array($response['status'] ?? '', ['completed', 'failed', 'incomplete', 'cancelled'], true)) {
            $batch = $this->plannedBatches($row)[(int) $call['batch']] ?? [];
            $this->finishCall($row, $call, $response, $batch);
            return;
        }
        if (in_array($result['status'], [401, 403, 404], true) || $age > self::WAIT_LIMIT) {
            $this->settleOpen($row, 'OpenAI response could not be collected; reservation counted as spent.');
            throw new \UnexpectedValueException('The OpenAI response could not be collected. Its reserved cost is counted as spent. No item was kept or dropped.');
        }
    }

    /** @param list<array<string, mixed>> $batch */
    private function finishCall(array $row, array $call, array $response, array $batch): void
    {
        $price = $row['plan']['price'];
        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
        $tokens = (int) ($usage['total_tokens'] ?? ((int) ($usage['input_tokens'] ?? 0) + (int) ($usage['output_tokens'] ?? 0)));
        $requestId = (int) $call['provider_request_id'];
        $status = (string) $response['status'];
        if ($tokens > 0) {
            $this->gate->settle($requestId, LiveDraftService::actualCost($price, $tokens), [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
                'total_tokens' => $tokens,
            ], 'OpenAI deal filter used ' . number_format($tokens) . ' tokens');
        } elseif ($status === 'failed') {
            $this->gate->release($requestId, 'OpenAI deal filter failed without usage');
        } else {
            $this->settleOpen($row, 'OpenAI deal filter reported no usage; reservation counted as spent.');
        }
        if ($status !== 'completed') {
            $this->setCall((int) $call['id'], 'failed');
            throw new \UnexpectedValueException('OpenAI did not finish the deal filter. No item was kept or dropped.');
        }
        try {
            $ids = array_map(static fn (array $item): int => (int) $item['id'], $batch);
            $parsed = DealFilterContent::parse(OpenAiResponses::output($response), $ids);
        } catch (\UnexpectedValueException $e) {
            $this->setCall((int) $call['id'], 'failed');
            throw new \UnexpectedValueException($e->getMessage() . ' No item was kept or dropped.');
        }
        $now = $this->db->now();
        $model = (string) $row['plan']['model'];
        $byId = [];
        foreach ($row['plan']['items'] as $item) {
            $byId[(int) $item['id']] = $item;
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            foreach ($parsed as $id => $result) {
                $pdo->prepare('INSERT INTO article_filters (article_id, content_hash, kind, reason, model, classified_at) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE content_hash = VALUES(content_hash), kind = VALUES(kind), reason = VALUES(reason), model = VALUES(model), classified_at = VALUES(classified_at)')
                    ->execute([$id, $byId[$id]['hash'], $result['kind'], $result['reason'], $model, $now]);
            }
            $this->setCall((int) $call['id'], 'done');
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        if ($this->pendingItems($this->forRun((int) $row['run_id'])) === []) {
            $this->finishRun($row);
        }
    }

    private function finishRun(array $row): void
    {
        $fresh = $this->forRun((int) $row['run_id']);
        foreach ($fresh['plan']['items'] ?? [] as $item) {
            if ($this->cached((int) $item['id'], (string) $item['hash']) === null) {
                throw new \UnexpectedValueException('The deal filter finished without classifying every item. No item was kept or dropped.');
            }
        }
        $this->db->pdo()->prepare("UPDATE deal_filters SET state = 'done', error_summary = NULL, updated_at = ? WHERE id = ? AND state = 'active'")
            ->execute([$this->db->now(), $row['id']]);
        $this->audit->record((int) $row['confirmed_by'], 'deal_filter.complete', 'run', $this->publicRunId((int) $row['run_id']), [
            'filtered' => count($this->promoMap((int) $row['run_id'])),
        ]);
    }

    private function fail(array $row, string $message): void
    {
        $message = mb_substr($message, 0, 255);
        $this->db->pdo()->prepare("UPDATE deal_filters SET state = 'failed', error_summary = ?, updated_at = ? WHERE id = ? AND state = 'active'")
            ->execute([$message, $this->db->now(), $row['id']]);
        $this->db->pdo()->prepare('UPDATE runs SET error_code = ?, error_summary = ? WHERE id = ? AND state <> ?')
            ->execute(['deal_filter_failed', $message, $row['run_id'], RunState::CANCELLED]);
        $this->audit->record((int) ($row['confirmed_by'] ?? 0) ?: null, 'deal_filter.fail', 'run', $this->publicRunId((int) $row['run_id']), ['reason' => $message]);
    }

    private function settleOpen(array $row, string $reason): void
    {
        $stmt = $this->db->pdo()->prepare("SELECT c.id, p.id AS request_id, p.predicted_cost_micros FROM deal_filter_calls c JOIN provider_requests p ON p.id = c.provider_request_id WHERE c.filter_id = ? AND p.status = 'reserved'");
        $stmt->execute([$row['id']]);
        foreach ($stmt->fetchAll() as $open) {
            $this->gate->settle((int) $open['request_id'], (int) $open['predicted_cost_micros'], ['assumed' => true], $reason);
            $this->setCall((int) $open['id'], 'failed');
        }
    }

    /** @return list<list<array<string, mixed>>> */
    private function plannedBatches(array $row): array
    {
        $byId = [];
        foreach ($row['plan']['items'] ?? [] as $item) {
            $byId[(int) $item['id']] = $item;
        }
        $items = [];
        foreach ($row['plan']['pending'] ?? [] as $id) {
            if (isset($byId[(int) $id])) {
                $items[] = $byId[(int) $id];
            }
        }
        return array_chunk($items, self::ITEMS_PER_CALL);
    }

    /** @return list<array<string, mixed>> */
    private function pendingItems(?array $row): array
    {
        if ($row === null) {
            return [];
        }
        $pending = [];
        foreach ($row['plan']['items'] ?? [] as $item) {
            if ($this->cached((int) $item['id'], (string) $item['hash']) === null) {
                $pending[] = $item;
            }
        }
        return $pending;
    }

    /** @return array{kind:string,reason:string}|null */
    private function cached(int $articleId, string $hash): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT kind, reason, content_hash FROM article_filters WHERE article_id = ?');
        $stmt->execute([$articleId]);
        $row = $stmt->fetch();
        if ($row === false || $row['content_hash'] !== $hash) {
            return null;
        }
        return ['kind' => (string) $row['kind'], 'reason' => (string) $row['reason']];
    }

    /** @return array<int, string|null> */
    private function sourceModes(): array
    {
        $out = [];
        foreach ($this->db->pdo()->query('SELECT id, deal_filter FROM sources')->fetchAll() as $source) {
            $out[(int) $source['id']] = $source['deal_filter'];
        }
        return $out;
    }

    private function applies(?string $mode): bool
    {
        if ($mode === 'on') {
            return true;
        }
        if ($mode === 'off') {
            return false;
        }
        return $this->settings()['enabled'];
    }

    /** @param list<array<string, mixed>> $batch */
    private function size(int $batch, array $items, ?array $price): array
    {
        $input = DealFilterContent::instructions() . DealFilterContent::input($items);
        $in = (int) ceil(strlen($input) / 3.5) + 200;
        $maxOut = 80 + 40 * count($items);
        $typicalOut = 20 + 18 * count($items);
        $typicalIn = intdiv($in, 2);
        $cost = static fn (int $tokens): int => $price === null ? 0 : SetupService::estimate($price['per_unit_micros'], $price['quantity'], $tokens);
        return [
            'batch' => $batch,
            'items' => count($items),
            'max_output_tokens' => $maxOut,
            'typical_tokens' => $typicalIn + $typicalOut,
            'max_tokens' => $in + $maxOut,
            'typical_micros' => $price === null ? 0 : LiveDraftService::actualCost($price, $typicalIn + $typicalOut),
            'max_micros' => max(1, $cost($in + $maxOut)),
        ];
    }

    private function doneBatches(int $filterId, int $round): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM deal_filter_calls WHERE filter_id = ? AND round = ? AND state = 'done'");
        $stmt->execute([$filterId, $round]);
        return (int) $stmt->fetchColumn();
    }

    private function callRow(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM deal_filter_calls WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    private function setCall(int $id, string $state): void
    {
        $this->db->pdo()->prepare('UPDATE deal_filter_calls SET state = ?, updated_at = ? WHERE id = ?')->execute([$state, $this->db->now(), $id]);
    }

    private function publicRunId(int $runId): string
    {
        return (string) $this->db->pdo()->query('SELECT public_id FROM runs WHERE id = ' . $runId)->fetchColumn();
    }

    public static function contentHash(array $article): string
    {
        return hash('sha256', (string) $article['title'] . "\n" . (string) ($article['allowed_excerpt'] ?? ''));
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
