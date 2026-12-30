<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Editorial\Exclusions;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Pipeline\RunState;
use MorningBrief\Domain\Research\LiveDraftContent;
use MorningBrief\Domain\Research\ResearchPacket;
use MorningBrief\Domain\Script\ScriptDraft;
use MorningBrief\Infrastructure\Adapters\OpenAiResponses;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Logger;
use MorningBrief\Infrastructure\Uuid;

/**
 * Owner-confirmed OpenAI research and scripting for one live-feed run.
 * Only advance(), called from the signed-in newsroom page, contacts OpenAI.
 */
final class LiveDraftService
{
    public const MAX_STORIES = 12;
    public const STORIES_PER_CALL = 4;
    public const SOURCES_PER_STORY = 3;
    public const MAX_ATTEMPTS = 2;
    public const MAX_ROUNDS = 3;
    private const WAIT_LIMIT = 3600;
    private const SCRIPT_CHARS_PER_STORY = 5500;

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
        private readonly ?SourceEnricher $enricher = null,
        private readonly ?WeatherService $weather = null,
    ) {
    }

    public function forRun(int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM live_drafts WHERE run_id = ?');
        $stmt->execute([$runId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $row['plan'] = json_decode((string) $row['plan_json'], true);
        return $row;
    }

    public function eligible(array $run): bool
    {
        if (!FeedMode::isLiveFeeds($run) || $run['state'] !== RunState::AWAITING_APPROVAL) {
            return false;
        }
        $draft = $this->forRun((int) $run['id']);
        if ($draft !== null) {
            return $draft['state'] === 'failed' && (int) $draft['round'] < self::MAX_ROUNDS
                && !($draft['stage'] === 'script' && $this->researched($draft) === []);
        }
        return ($run['current_stage'] ?? '') === 'select';
    }

    /** Builds the plan and its costs without contacting any provider. */
    public function quote(array $run): array
    {
        $runId = (int) $run['id'];
        $draft = $this->forRun($runId);
        $round = $draft === null ? 1 : (int) $draft['round'] + 1;
        $plan = $draft['plan'] ?? $this->newPlan($run);
        $reasons = [];
        if (!$this->eligible($run)) {
            $reasons[] = 'This run cannot start a live draft.';
        }
        if ($plan['stories'] === []) {
            $reasons[] = 'No included stories with usable source text are available.';
        }
        $done = $draft === null ? [] : $this->doneBatches((int) $draft['id']);
        $calls = [];
        $models = [];
        $prices = [];
        foreach (['research', 'script'] as $role) {
            $models[$role] = $this->setup->model($role);
            $price = $this->setup->price($role);
            $prices[$role] = $price === null ? null : [
                'per_unit_micros' => (int) $price['per_unit_micros'],
                'quantity' => (int) $price['quantity'],
                'version' => (string) $price['pricing_version'],
            ];
        }
        $plan['models'] = $models;
        $plan['prices'] = $prices;
        $batches = array_chunk($plan['stories'], self::STORIES_PER_CALL);
        foreach ($batches as $i => $batch) {
            if (!in_array($i, $done, true)) {
                $extra = isset($plan['version']) ? str_repeat('x', 1500 * count($batch)) : '';
                $calls[] = $this->size('research', $i, count($batch), LiveDraftContent::researchInstructions() . LiveDraftContent::researchInput($batch) . $extra, $plan, $prices['research']);
            }
        }
        $scriptInput = LiveDraftContent::scriptInstructions() . str_repeat('x', self::SCRIPT_CHARS_PER_STORY * count($plan['stories']) + (isset($plan['weather']) ? 1500 : 0));
        $calls[] = $this->size('script', 0, count($plan['stories']), $scriptInput, $plan, $prices['script']);

        foreach (['research', 'script'] as $role) {
            $roleMax = array_sum(array_column(array_filter($calls, static fn (array $c): bool => $c['role'] === $role), 'max_micros'));
            $check = $this->gate->previewLiveDraft($role, $runId, max(1, $roleMax));
            foreach ($check['reasons'] as $code => $reason) {
                $label = str_starts_with($code, 'monthly') || str_starts_with($code, 'run') || $code === 'credential_openai' ? $reason : ($role === 'research' ? 'Research: ' : 'Script: ') . $reason;
                $reasons[] = $label;
            }
        }
        $max = array_sum(array_column($calls, 'max_micros'));
        $typical = array_sum(array_column($calls, 'typical_micros'));
        $warning = false;
        if ($prices['research'] !== null && $prices['script'] !== null && $max > 0) {
            $whole = $this->gate->previewLiveDraft('script', $runId, $max);
            foreach (['monthly_exceeded', 'run_exceeded'] as $code) {
                if (isset($whole['reasons'][$code])) {
                    $reasons[] = str_replace('This call', 'This draft', $whole['reasons'][$code]);
                }
            }
            $warning = $whole['warning'];
        }
        $reasons = array_values(array_unique(array_map(static fn (string $r): string => str_replace('This call', 'This draft', $r), $reasons)));
        $token = hash_hmac('sha256', implode('|', [$run['public_id'], $round, json_encode([$plan, $calls])]), $this->appKey);
        return [
            'allowed' => $reasons === [],
            'reasons' => $reasons,
            'plan' => $plan,
            'calls' => $calls,
            'round' => $round,
            'typical_micros' => $typical,
            'max_micros' => $max,
            'warning' => $warning,
            'token' => $token,
        ];
    }

    private function newPlan(array $run): array
    {
        $format = (array) $this->settings->get('format');
        $programme = (array) $this->settings->get('programme');
        $minutes = max(1, min(60, (int) ($format['target_minutes'] ?? 15)));
        $auto = ScheduleService::automaticFor($this->db, (int) $run['id']);
        if ($auto !== null && $auto['episode_minutes'] !== null) {
            $override = (int) $auto['episode_minutes'];
            $ratio = $override / $minutes;
            $format['min_minutes'] = max(1, (int) round((int) ($format['min_minutes'] ?? 10) * $ratio));
            $format['max_minutes'] = max($override + 1, (int) ceil((int) ($format['max_minutes'] ?? 20) * $ratio));
            $minutes = $override;
        }
        $wpm = max(80, min(220, (int) ($format['words_per_minute'] ?? 150)));
        $rules = $this->settings->exclusions();
        $exclusions = new Exclusions();
        $stmt = $this->db->pdo()->prepare(
            'SELECT st.id, st.public_id, st.canonical_title, st.summary, sel.classification, sel.reason_json FROM selections sel
             JOIN stories st ON st.id = sel.story_id WHERE sel.run_id = ? AND sel.included = 1 ORDER BY sel.`rank`, sel.id'
        );
        $stmt->execute([(int) $run['id']]);
        $included = $stmt->fetchAll();
        $articles = $this->db->pdo()->prepare(
            'SELECT a.*, s.normalized_url, s.host, s.publisher AS source_publisher, s.independence_group FROM story_articles sa
             JOIN articles a ON a.id = sa.article_id JOIN sources s ON s.id = a.source_id
             WHERE sa.story_id = ? AND s.enabled = 1 ORDER BY a.published_at DESC, a.id LIMIT 10'
        );
        $stories = [];
        $skipped = 0;
        foreach ($included as $row) {
            if ($exclusions->evaluate($row['canonical_title'] . ' ' . $row['summary'], $rules)['blocked']) {
                $skipped++;
                continue;
            }
            $articles->execute([(int) $row['id']]);
            $sources = [];
            $memory = (json_decode((string) $row['reason_json'], true) ?: [])['memory'] ?? null;
            $rows = $articles->fetchAll();
            if (is_array($memory) && ($memory['fresh'] ?? []) !== []) {
                usort($rows, static fn (array $x, array $y): int => in_array((int) $y['id'], $memory['fresh'], true) <=> in_array((int) $x['id'], $memory['fresh'], true));
            }
            foreach ($rows as $a) {
                $meta = json_decode((string) $a['metadata_json'], true) ?: [];
                if (!empty($meta['fixture']) || preg_match('#^https?://#i', (string) ($a['original_url'] ?: $a['canonical_url'])) !== 1 || FeedMode::isFixtureHost((string) $a['host']) || $exclusions->evaluate($a['title'] . ' ' . $a['allowed_excerpt'], $rules)['blocked']) {
                    continue;
                }
                $key = 's' . (count($stories) + 1);
                $text = mb_substr((string) $a['allowed_excerpt'], 0, 500);
                $kind = 'feed_summary';
                if (is_string($meta['excerpt'] ?? null) && !$exclusions->evaluate($meta['excerpt'], $rules)['blocked']) {
                    $text = mb_substr($meta['excerpt'], 0, \MorningBrief\Infrastructure\Adapters\ArticleExcerpt::LIMIT);
                    $kind = 'feed_excerpt';
                }
                $sources[] = [
                    'key' => $key . '-' . (count($sources) + 1),
                    'article_id' => (int) $a['id'],
                    'url' => (string) ($a['original_url'] ?: $a['canonical_url']),
                    'publisher' => (string) ($a['publisher'] ?: ($a['source_publisher'] ?: $a['host'])),
                    'group' => (string) ($a['independence_group'] ?: $a['host']),
                    'title' => LiveDraftContent::redact((string) $a['title']),
                    'text' => LiveDraftContent::redact($text),
                    'kind' => $kind,
                    'feed' => (string) $a['normalized_url'],
                    'published' => $a['published_at'] === null ? 'unknown' : substr((string) $a['published_at'], 0, 16),
                    'retrieved' => substr((string) $a['retrieved_at'], 0, 16),
                ];
                if (count($sources) === self::SOURCES_PER_STORY) {
                    break;
                }
            }
            if ($sources === []) {
                $skipped++;
                continue;
            }
            if (count($stories) === self::MAX_STORIES) {
                $skipped++;
                continue;
            }
            $story = ['id' => (int) $row['id'], 'key' => 's' . (count($stories) + 1), 'public_id' => (string) $row['public_id'], 'title' => (string) $row['canonical_title'], 'classification' => (string) $row['classification'], 'sources' => $sources];
            if (is_array($memory) && $row['classification'] === 'update') {
                $story['title'] = $sources[0]['title'];
                $story['recap'] = ['when' => (string) $memory['when'], 'headline' => (string) $memory['title'], 'summary' => (string) $memory['summary'], 'claims' => array_slice((array) $memory['claims'], 0, 2)];
            }
            $stories[] = $story;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($run['local_date'] ?? '')) ?: $this->clock->nowIn('Europe/London');
        $weather = $this->weather?->active();
        $style = ['tone' => (string) ($format['tone'] ?? 'warm_professional'), 'humour' => (string) ($format['humour'] ?? 'light')];
        return [
            'style' => $style,
            'min_minutes' => max(1, min($minutes, (int) ($format['min_minutes'] ?? 10))),
            'stories' => $stories,
            'skipped' => $skipped,
            'date' => $date->format('Y-m-d'),
            'date_words' => $date->format('l j F Y'),
            'programme' => (string) ($programme['name'] ?? 'The Morning Brief'),
            'hosts' => ['A' => (string) ($programme['host_a'] ?? 'Presenter A'), 'B' => (string) ($programme['host_b'] ?? 'Presenter B')],
            'target_minutes' => $minutes,
            'max_minutes' => max($minutes, (int) ($format['max_minutes'] ?? 20)),
            'wpm' => $wpm,
            'target_words' => $minutes * $wpm,
            'version' => 2,
        ] + ($weather === null ? [] : ['weather' => ['location' => $weather, 'timezone' => (string) ($programme['timezone'] ?? 'Europe/London')]]);
    }

    private function size(string $role, int $batch, int $stories, string $input, array $plan, ?array $price): array
    {
        $in = (int) ceil(strlen($input) / 3.5) + 400;
        if ($role === 'research') {
            $maxOut = min(18000, 6000 + 3000 * $stories);
            $typicalOut = 1000 + 700 * $stories;
        } else {
            $visible = (int) ceil($plan['target_words'] * 2.2);
            $maxOut = max(12000, min(32000, $visible * 2 + 8000));
            $typicalOut = $visible + 2000;
        }
        $typicalIn = intdiv($in, 2);
        $cost = static fn (int $tokens): int => $price === null ? 0 : SetupService::estimate($price['per_unit_micros'], $price['quantity'], $tokens);
        return [
            'role' => $role,
            'batch' => $batch,
            'stories' => $stories,
            'max_output_tokens' => $maxOut,
            'typical_tokens' => $typicalIn + $typicalOut,
            'max_tokens' => $in + $maxOut,
            'typical_micros' => $price === null ? 0 : self::actualCost($price, $typicalIn + $typicalOut),
            'max_micros' => $cost($in + $maxOut),
        ];
    }

    public static function actualCost(array $price, int $tokens): int
    {
        $numerator = $price['per_unit_micros'] * max(0, $tokens);
        return intdiv($numerator, $price['quantity']) + ($numerator % $price['quantity'] === 0 ? 0 : 1);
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
        $now = $this->db->now();
        $plan = $quote['plan'] + ['calls' => []];
        $plan['calls'] = $quote['calls'];
        $spend = $this->gate->spend($runId);
        $before = $spend['committed'] + $spend['reserved'];
        $stage = $plan['calls'][0]['role'];
        $pdo = $this->db->pdo();
        if ($existing === null) {
            $stmt = $pdo->prepare("INSERT IGNORE INTO live_drafts (run_id, round, state, stage, confirmed_by, confirmed_at, estimate_micros, ceiling_micros, spent_before_micros, plan_json, updated_at) VALUES (?, 1, 'active', ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$runId, $stage, $userId, $now, $quote['typical_micros'], $quote['max_micros'], $before, self::json($plan), $now]);
        } else {
            $stmt = $pdo->prepare("UPDATE live_drafts SET round = ?, state = 'active', stage = ?, confirmed_by = ?, confirmed_at = ?, estimate_micros = ?, ceiling_micros = ?, spent_before_micros = ?, plan_json = ?, error_summary = NULL, updated_at = ? WHERE id = ? AND state = 'failed' AND round = ?");
            $stmt->execute([$quote['round'], $stage, $userId, $now, $quote['typical_micros'], $quote['max_micros'], $before, self::json($plan), $now, $existing['id'], $existing['round']]);
        }
        if ($stmt->rowCount() === 1) {
            $this->audit->record($userId, 'live_draft.confirm', 'run', (string) $run['public_id'], [
                'round' => $quote['round'],
                'estimate_micros' => $quote['typical_micros'],
                'ceiling_micros' => $quote['max_micros'],
                'models' => $plan['models'],
            ]);
        }
        return ['ok' => true, 'error' => null];
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Makes at most one OpenAI request for this run's confirmed draft. */
    public function advance(array $run): array
    {
        $runId = (int) $run['id'];
        $draft = $this->forRun($runId);
        if ($draft === null || $draft['state'] !== 'active' || !FeedMode::isLiveFeeds($run) || $run['state'] === RunState::CANCELLED) {
            return $this->progress($runId);
        }
        $pdo = $this->db->pdo();
        $token = Uuid::v4();
        $lease = $pdo->prepare("UPDATE live_drafts SET lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL 90 SECOND WHERE id = ? AND state = 'active' AND (lease_until IS NULL OR lease_until < UTC_TIMESTAMP(6))");
        $lease->execute([$token, $draft['id']]);
        if ($lease->rowCount() !== 1) {
            return $this->progress($runId);
        }
        ignore_user_abort(true);
        @set_time_limit(60);
        try {
            $draft = $this->forRun($runId);
            $this->step($draft);
        } catch (\UnexpectedValueException $e) {
            $this->fail($draft, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->log('error', 'live_draft_failed', ['draft' => $draft['id'], 'type' => $e::class]);
            $this->settleOpen($draft, 'Live draft stopped unexpectedly; the reserved amount is counted as spent.');
            $this->fail($draft, 'The live draft stopped unexpectedly. Any open reservation is counted as spent.');
        } finally {
            $pdo->prepare('UPDATE live_drafts SET lease_token = NULL, lease_until = NULL WHERE id = ? AND lease_token = ?')->execute([$draft['id'], $token]);
        }
        return $this->progress($runId);
    }

    private function settleOpen(array $draft, string $reason): void
    {
        $stmt = $this->db->pdo()->prepare("SELECT c.id, p.id AS request_id, p.predicted_cost_micros FROM live_draft_calls c JOIN provider_requests p ON p.id = c.provider_request_id WHERE c.draft_id = ? AND p.status = 'reserved'");
        $stmt->execute([$draft['id']]);
        foreach ($stmt->fetchAll() as $row) {
            $this->gate->settle((int) $row['request_id'], (int) $row['predicted_cost_micros'], ['assumed' => true], $reason);
            $this->setCall((int) $row['id'], 'failed');
        }
    }

    private function step(array $draft): void
    {
        $plan = $draft['plan'];
        $stmt = $this->db->pdo()->prepare('SELECT * FROM live_draft_calls WHERE draft_id = ? AND round = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$draft['id'], $draft['round']]);
        $last = $stmt->fetch() ?: null;

        if ($last !== null && $last['state'] === 'sending') {
            $this->settleOpen($draft, 'Outcome of the OpenAI request is unknown; the reserved amount is counted as spent.');
            throw new \UnexpectedValueException('The connection to OpenAI was interrupted while sending a request. Its reserved cost is counted as spent and it was not sent again.');
        }
        if ($last !== null && $last['state'] === 'waiting') {
            $this->poll($draft, $last);
            return;
        }

        $next = null;
        foreach ($plan['calls'] as $call) {
            $rows = $this->db->pdo()->prepare('SELECT state, attempt FROM live_draft_calls WHERE draft_id = ? AND round = ? AND role = ? AND batch = ? ORDER BY attempt DESC LIMIT 1');
            $rows->execute([$draft['id'], $draft['round'], $call['role'], $call['batch']]);
            $row = $rows->fetch();
            if ($row !== false && $row['state'] === 'done') {
                continue;
            }
            if ($row !== false && ($row['state'] !== 'retry' || (int) $row['attempt'] >= self::MAX_ATTEMPTS)) {
                throw new \UnexpectedValueException('The live draft could not continue.');
            }
            $next = $call + ['attempt' => $row === false ? 1 : (int) $row['attempt'] + 1];
            break;
        }
        if ($next === null) {
            throw new \UnexpectedValueException('The live draft could not continue.');
        }
        if ($next['role'] === 'research' && isset($plan['version']) && $this->enricher !== null && !in_array($next['batch'], $plan['enriched'] ?? [], true)) {
            $offset = $next['batch'] * self::STORIES_PER_CALL;
            $batch = $this->enricher->enrich(array_slice($plan['stories'], $offset, self::STORIES_PER_CALL), $this->settings->exclusions());
            array_splice($plan['stories'], $offset, count($batch), $batch);
            $plan['enriched'][] = $next['batch'];
            $this->db->pdo()->prepare('UPDATE live_drafts SET plan_json = ?, updated_at = ? WHERE id = ?')->execute([self::json($plan), $this->db->now(), $draft['id']]);
            return;
        }
        if ($next['role'] === 'script' && isset($plan['weather']) && !isset($plan['weather']['result']) && $this->researched($draft) !== []) {
            $result = $this->weather === null
                ? ['status' => 'skipped', 'reason' => 'Weather is unavailable.']
                : $this->weather->forDraft($plan['weather']['location'], $plan['date'], $plan['weather']['timezone']);
            if ($result['status'] === 'ok') {
                $text = implode(' ', array_column($result['packet']['claims'], 'assertion'));
                if ((new Exclusions())->evaluate($text, $this->settings->exclusions())['blocked']) {
                    unset($result['packet']);
                    $result = ['status' => 'skipped', 'reason' => 'The forecast matched an exclusion rule.'] + $result;
                }
            }
            $plan['weather']['result'] = $result;
            $this->db->pdo()->prepare('UPDATE live_drafts SET plan_json = ?, updated_at = ? WHERE id = ?')->execute([self::json($plan), $this->db->now(), $draft['id']]);
            $this->audit->record((int) $draft['confirmed_by'], 'weather.' . ($result['status'] === 'ok' ? 'fetched' : 'skipped'), 'run', $this->publicRunId((int) $draft['run_id']), [
                'provider' => 'metoffice', 'plan' => 'free', 'cost_micros' => 0, 'reason' => $result['reason'] ?? null,
            ]);
            return;
        }
        $this->sendCall($draft, $next);
    }

    private function sendCall(array $draft, array $call): void
    {
        $plan = $draft['plan'];
        $role = $call['role'];
        $model = $plan['models'][$role];
        $price = $this->setup->price($role);
        if ($this->setup->model($role) !== $model || $price === null || $price['pricing_version'] !== $plan['prices'][$role]['version']) {
            throw new \UnexpectedValueException('The model or price changed after you confirmed. Review the estimate again.');
        }
        $key = $this->setup->credential('openai');
        if ($key === null) {
            throw new \UnexpectedValueException('The OpenAI API key is missing.');
        }
        if ($role === 'research') {
            $batch = array_chunk($plan['stories'], self::STORIES_PER_CALL)[$call['batch']];
            $payload = OpenAiResponses::request($model, 'live_research', LiveDraftContent::researchInstructions(), LiveDraftContent::researchInput($batch), LiveDraftContent::researchSchema($batch), $call['max_output_tokens']);
        } else {
            $stories = $this->researched($draft);
            if ($stories === []) {
                throw new \UnexpectedValueException('Research found no usable claims, so no script was written.');
            }
            $stories = self::withWeather($plan, $stories);
            $input = LiveDraftContent::scriptInput($plan, $stories);
            $payload = OpenAiResponses::request($model, 'live_script', LiveDraftContent::scriptInstructions(), $input, LiveDraftContent::scriptSchema($stories), $call['max_output_tokens']);
        }
        $pdo = $this->db->pdo();
        $requestKey = 'live-draft:' . $draft['id'] . ':' . $draft['round'] . ':' . $role . ':' . $call['batch'] . ':' . $call['attempt'];
        $reserved = $this->gate->reserveLiveDraft($role, (int) $draft['run_id'], (int) $draft['id'], $requestKey, $call['max_micros']);
        if (!$reserved['allowed']) {
            throw new \UnexpectedValueException('Stopped before the next paid call. ' . implode(' ', $reserved['reasons']));
        }
        $now = $this->db->now();
        try {
            $pdo->prepare("INSERT INTO live_draft_calls (draft_id, round, role, batch, attempt, state, provider_request_id, max_output_tokens, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'sending', ?, ?, ?, ?)")
                ->execute([$draft['id'], $draft['round'], $role, $call['batch'], $call['attempt'], $reserved['request_id'], $call['max_output_tokens'], $now, $now]);
        } catch (\Throwable $e) {
            $this->gate->release((int) $reserved['request_id'], 'Live draft request was not sent.');
            throw $e;
        }
        $row = $this->callRow((int) $pdo->lastInsertId());

        $result = $this->openai->create($key, $payload);
        $status = $result['status'];
        $id = $result['json']['id'] ?? null;
        $requestId = (int) $reserved['request_id'];
        if ($status >= 200 && $status < 300 && is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,120}$/', $id) === 1) {
            $pdo->prepare("UPDATE live_draft_calls SET state = 'waiting', response_id = ?, updated_at = ? WHERE id = ?")->execute([$id, $this->db->now(), $row['id']]);
            $pdo->prepare('UPDATE provider_requests SET external_request_id = ? WHERE id = ?')->execute([$id, $requestId]);
            $row = $this->callRow((int) $row['id']);
            if (!in_array($result['json']['status'] ?? '', ['queued', 'in_progress', ''], true)) {
                $this->finish($draft, $row, $result['json']);
            }
            return;
        }
        $unbilled = !$result['sent'] || ($status >= 400 && $status < 500 && $status !== 408);
        $message = $status >= 200 && $status < 300 ? 'OpenAI returned no response ID.' : OpenAiResponses::errorMessage($status, $result['json']);
        if ($unbilled) {
            $this->gate->release($requestId, 'OpenAI ' . $role . ' was not billed: ' . $message);
            $retry = (!$result['sent'] || ($status === 429 && ($result['json']['error']['code'] ?? '') !== 'insufficient_quota')) && $call['attempt'] < self::MAX_ATTEMPTS;
            $this->setCall((int) $row['id'], $retry ? 'retry' : 'failed');
            if ($retry) {
                return;
            }
            throw new \UnexpectedValueException($message . ' Nothing was charged for this call.');
        }
        $this->gate->settle($requestId, $call['max_micros'], ['assumed' => true], 'OpenAI ' . $role . ' outcome unknown; reservation counted as spent.');
        $this->setCall((int) $row['id'], 'failed');
        throw new \UnexpectedValueException($message . ' The call may have been billed, so its reserved cost is counted as spent and it was not retried.');
    }

    private function poll(array $draft, array $call): void
    {
        $key = $this->setup->credential('openai');
        $age = time() - (int) strtotime($call['created_at'] . ' UTC');
        if ($key === null) {
            $this->settleOpen($draft, 'OpenAI key removed while a response was pending; reservation counted as spent.');
            throw new \UnexpectedValueException('The OpenAI API key was removed while a response was pending.');
        }
        $result = $this->openai->retrieve($key, (string) $call['response_id']);
        $response = $result['json'];
        if ($result['status'] === 200 && in_array($response['status'] ?? '', ['completed', 'failed', 'incomplete', 'cancelled'], true)) {
            $this->finish($draft, $call, $response);
            return;
        }
        if (in_array($result['status'], [401, 403, 404], true) || $age > self::WAIT_LIMIT) {
            $this->settleOpen($draft, 'OpenAI response could not be collected; reservation counted as spent.');
            throw new \UnexpectedValueException('The OpenAI response could not be collected. Its reserved cost is counted as spent.');
        }
    }

    private function finish(array $draft, array $call, array $response): void
    {
        $role = (string) $call['role'];
        $price = $draft['plan']['prices'][$role];
        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
        $tokens = (int) ($usage['total_tokens'] ?? ((int) ($usage['input_tokens'] ?? 0) + (int) ($usage['output_tokens'] ?? 0)));
        $requestId = (int) $call['provider_request_id'];
        $status = (string) $response['status'];
        if ($tokens > 0) {
            $this->gate->settle($requestId, self::actualCost($price, $tokens), [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
                'total_tokens' => $tokens,
            ], 'OpenAI ' . $role . ' used ' . number_format($tokens) . ' tokens');
        } elseif ($status === 'failed') {
            $this->gate->release($requestId, 'OpenAI ' . $role . ' failed without usage');
        } else {
            $this->settleOpen($draft, 'OpenAI ' . $role . ' reported no usage; reservation counted as spent.');
        }
        if ($status !== 'completed') {
            $this->setCall((int) $call['id'], 'failed');
            $reason = $response['incomplete_details']['reason'] ?? '';
            throw new \UnexpectedValueException(match (true) {
                $reason === 'max_output_tokens' => 'OpenAI ran out of output space before finishing the ' . $role . ' step.',
                $reason === 'content_filter' => 'OpenAI\'s content filter stopped the ' . $role . ' step.',
                default => 'OpenAI did not finish the ' . $role . ' step.',
            });
        }
        try {
            $output = OpenAiResponses::output($response);
            $rules = $this->settings->exclusions();
            if ($role === 'research') {
                $batch = array_chunk($draft['plan']['stories'], self::STORIES_PER_CALL)[(int) $call['batch']];
                $result = LiveDraftContent::research($output, $batch, $rules, $this->clock->nowUtc()->format('Y-m-d H:i:s'));
                $this->storeResearch($draft, $call, $batch, $result['packets']);
                if ($this->progress((int) $draft['run_id'])['done'] === count(array_chunk($draft['plan']['stories'], self::STORIES_PER_CALL)) && $this->researched($draft) === []) {
                    $this->fail($draft, 'Research found no usable claims, so no script was written.');
                }
                return;
            }
            $script = LiveDraftContent::script($output, $draft['plan'], self::withWeather($draft['plan'], $this->researched($draft)), $rules);
            $this->storeScript($draft, $call, $script);
        } catch (\UnexpectedValueException $e) {
            $this->setCall((int) $call['id'], 'failed');
            throw $e;
        }
    }

    private function storeResearch(array $draft, array $call, array $batch, array $packets): void
    {
        $pdo = $this->db->pdo();
        $runId = (int) $draft['run_id'];
        $ids = array_column($batch, 'id', 'key');
        $now = $this->db->now();
        $pdo->beginTransaction();
        try {
            foreach ($packets as $packet) {
                $storyId = $ids[$packet['key']];
                $model = $draft['plan']['models']['research'];
                $packet['model'] = $model;
                $pdo->prepare("INSERT INTO research_packets (run_id, story_id, schema_version, adapter_identity, validation_status, packet_json, created_at) VALUES (?, ?, ?, 'openai:research', 'valid', ?, ?)")
                    ->execute([$runId, $storyId, ResearchPacket::SCHEMA, self::json($packet), $now]);
                $articles = array_column($packet['sources'], 'article_id', 'source_id');
                foreach ($packet['claims'] as $claim) {
                    $pdo->prepare('INSERT INTO claims (story_id, run_id, external_claim_key, text, classification, status, as_of, qualification, confidence_note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                        ->execute([$storyId, $runId, $claim['claim_id'], $claim['assertion'], $claim['classification'], $claim['status'], $now, $claim['qualification'], $claim['corroboration'], $now]);
                    $claimId = (int) $pdo->lastInsertId();
                    foreach ($claim['source_ids'] as $ref) {
                        $pdo->prepare("INSERT INTO claim_sources (claim_id, article_id, relationship, evidence_note) VALUES (?, ?, 'supports', 'Stored source excerpt.')")->execute([$claimId, $articles[$ref]]);
                    }
                }
            }
            $this->setCall((int) $call['id'], 'done');
            if (count($this->doneBatches((int) $draft['id'])) === count(array_chunk($draft['plan']['stories'], self::STORIES_PER_CALL))) {
                $count = (int) $pdo->query('SELECT COUNT(*) FROM research_packets WHERE run_id = ' . $runId)->fetchColumn();
                $this->recordStage($runId, 'research', ['researched' => $count, 'feed_mode' => FeedMode::LIVE_FEEDS, 'note' => 'Live research stored from source excerpts.']);
                $pdo->prepare("UPDATE live_drafts SET stage = 'script', updated_at = ? WHERE id = ?")->execute([$now, $draft['id']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private function storeScript(array $draft, array $call, array $script): void
    {
        $pdo = $this->db->pdo();
        $runId = (int) $draft['run_id'];
        $now = $this->db->now();
        $json = self::json($script);
        $voices = $this->setup->voices();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO scripts (run_id, version, status, model, prompt_version, schema_version, content_hash, script_json, created_at) VALUES (?, 1, 'live_draft', ?, ?, ?, ?, ?, ?)")
                ->execute([$runId, $draft['plan']['models']['script'], LiveDraftContent::SCRIPT_PROMPT, ScriptDraft::SCHEMA, hash('sha256', $json), $json, $now]);
            $scriptId = (int) $pdo->lastInsertId();
            $insert = $pdo->prepare("INSERT INTO segments (script_id, chapter_key, segment_key, speaker, voice_id, position, display_text, spoken_text, claim_ids_json, estimated_ms, content_hash, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft')");
            foreach ($script['segments'] as $s) {
                $voice = $voices[$s['speaker_id']] ?? null;
                $insert->execute([$scriptId, $s['chapter_id'], $s['segment_id'], $s['speaker_id'], $voice['id'] ?? null, $s['order'], $s['display_text'], $s['spoken_text'], self::json($s['claim_ids']), $s['estimated_seconds'] * 1000, hash('sha256', $s['speaker_id'] . $s['spoken_text'])]);
            }
            $this->setCall((int) $call['id'], 'done');
            $this->recordStage($runId, 'script', ['segments' => count($script['segments']), 'feed_mode' => FeedMode::LIVE_FEEDS, 'note' => 'Live draft script stored.']);
            $pdo->prepare("UPDATE live_drafts SET state = 'done', stage = 'done', updated_at = ? WHERE id = ?")->execute([$now, $draft['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $this->audit->record((int) $draft['confirmed_by'], 'live_draft.complete', 'run', $this->publicRunId($runId), ['segments' => count($script['segments'])]);
    }

    private function recordStage(int $runId, string $stage, array $progress): void
    {
        $now = $this->db->now();
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state, error_summary, progress_json, started_at, finished_at) VALUES (?, ?, 'live_draft', 1, 'succeeded', ?, ?, ?, ?) ON DUPLICATE KEY UPDATE progress_json = VALUES(progress_json)")
            ->execute([$runId, $stage, $progress['note'], self::json($progress), $now, $now]);
        $pdo->prepare('UPDATE runs SET current_stage = ?, heartbeat_at = ? WHERE id = ?')->execute([$stage, $now, $runId]);
    }

    private static function withWeather(array $plan, array $stories): array
    {
        $packet = $plan['weather']['result']['packet'] ?? null;
        return is_array($packet) && $stories !== [] ? [...$stories, $packet] : $stories;
    }

    /** Research packets for the run, plus the weather item when one was used. */
    public function packets(int $runId): array
    {
        $draft = $this->forRun($runId);
        return $draft === null ? [] : self::withWeather($draft['plan'], $this->researched($draft));
    }

    private function researched(array $draft): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT story_id, packet_json FROM research_packets WHERE run_id = ?');
        $stmt->execute([$draft['run_id']]);
        $packets = [];
        foreach ($stmt->fetchAll() as $row) {
            $packets[(int) $row['story_id']] = json_decode((string) $row['packet_json'], true);
        }
        $out = [];
        foreach ($draft['plan']['stories'] as $story) {
            if (isset($packets[$story['id']])) {
                $out[] = $packets[$story['id']];
            }
        }
        return $out;
    }

    /** @return list<int> */
    private function doneBatches(int $draftId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT batch FROM live_draft_calls WHERE draft_id = ? AND role = 'research' AND state = 'done'");
        $stmt->execute([$draftId]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function callRow(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM live_draft_calls WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    private function setCall(int $id, string $state): void
    {
        $this->db->pdo()->prepare('UPDATE live_draft_calls SET state = ?, updated_at = ? WHERE id = ?')->execute([$state, $this->db->now(), $id]);
    }

    private function fail(array $draft, string $message): void
    {
        $message = mb_substr($message, 0, 255);
        $this->db->pdo()->prepare("UPDATE live_drafts SET state = 'failed', error_summary = ?, updated_at = ? WHERE id = ? AND state = 'active'")->execute([$message, $this->db->now(), $draft['id']]);
        $this->audit->record((int) $draft['confirmed_by'], 'live_draft.fail', 'run', $this->publicRunId((int) $draft['run_id']), ['reason' => $message]);
    }

    private function publicRunId(int $runId): string
    {
        return (string) $this->db->pdo()->query('SELECT public_id FROM runs WHERE id = ' . $runId)->fetchColumn();
    }

    public function progress(int $runId): array
    {
        $draft = $this->forRun($runId);
        if ($draft === null) {
            return ['state' => 'none', 'done' => 0, 'total' => 0, 'label' => ''];
        }
        $batches = count(array_chunk($draft['plan']['stories'], self::STORIES_PER_CALL));
        $total = $batches + 1;
        $done = count($this->doneBatches((int) $draft['id'])) + ($draft['state'] === 'done' ? 1 : 0);
        $label = match (true) {
            $draft['state'] === 'done' => 'Live draft ready.',
            $draft['state'] === 'failed' => (string) $draft['error_summary'],
            $done < $batches => 'Researching stories: part ' . ($done + 1) . ' of ' . $batches . '.',
            default => 'Writing the script.',
        };
        return ['state' => (string) $draft['state'], 'done' => $done, 'total' => $total, 'label' => $label];
    }

    public function view(array $run): array
    {
        $runId = (int) $run['id'];
        $draft = $this->forRun($runId);
        return [
            'draft' => $draft,
            'eligible' => $this->eligible($run),
            'progress' => $this->progress($runId),
            'packets' => $draft === null ? [] : self::withWeather($draft['plan'], $this->researched($draft)),
            'spend' => $draft === null ? ['committed' => 0, 'reserved' => 0] : $this->gate->spend($runId),
            'mock' => $this->openai->isMock(),
        ];
    }
}
