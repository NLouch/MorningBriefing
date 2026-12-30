<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Audio\Mp3;
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Pipeline\RunState;
use MorningBrief\Domain\Setup\ElevenLabsError;
use MorningBrief\Infrastructure\Adapters\ElevenLabsSpeech;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;
use MorningBrief\Infrastructure\Logger;
use MorningBrief\Infrastructure\Uuid;

/** Owner-confirmed ElevenLabs voice samples and review audio for a finished live draft. */
final class LiveAudioService
{
    public const KINDS = ['sample', 'mix'];
    public const SAMPLE_TEXT = 'Good morning, and welcome to The Morning Brief. Here is what you need to know today.';
    public const MAX_ATTEMPTS = 2;
    public const MAX_ROUNDS = 8;
    public const MAX_CLIPS = 300;
    private const STEP_SECONDS = 6;
    private const STEP_CLIPS = 3;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly SetupService $setup,
        private readonly PaidCallGate $gate,
        private readonly ElevenLabsSpeech $speech,
        private readonly FileStore $store,
        private readonly Audit $audit,
        private readonly Logger $logger,
        private readonly string $appKey,
    ) {
    }

    public function job(int $runId, string $kind): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM live_audio WHERE run_id = ? AND kind = ?');
        $stmt->execute([$runId, $kind]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $row['plan'] = json_decode((string) $row['plan_json'], true);
        $row['result'] = $row['result_json'] === null ? null : json_decode((string) $row['result_json'], true);
        return $row;
    }

    private function script(array $run): ?array
    {
        if (!FeedMode::isLiveFeeds($run) || $run['state'] !== RunState::AWAITING_APPROVAL) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare("SELECT s.id, s.script_json FROM live_drafts d JOIN scripts s ON s.run_id = d.run_id AND s.status = 'live_draft' WHERE d.run_id = ? AND d.state = 'done' ORDER BY s.version DESC LIMIT 1");
        $stmt->execute([(int) $run['id']]);
        $row = $stmt->fetch();
        return $row === false ? null : ['id' => (int) $row['id'], 'script' => json_decode((string) $row['script_json'], true)];
    }

    private function clips(int $audioId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM live_audio_clips WHERE audio_id = ? ORDER BY position');
        $stmt->execute([$audioId]);
        return $stmt->fetchAll();
    }

    public function eligible(array $run, string $kind): bool
    {
        if (!in_array($kind, self::KINDS, true) || $this->script($run) === null) {
            return false;
        }
        $job = $this->job((int) $run['id'], $kind);
        if ($job === null) {
            return true;
        }
        if ((int) $job['round'] >= self::MAX_ROUNDS || $job['state'] === 'active') {
            return false;
        }
        if ($job['state'] === 'failed') {
            return true;
        }
        return $kind === 'sample' && ($job['plan']['model'] !== $this->setup->model('tts') || $job['plan']['voices'] !== $this->voices());
    }

    private function voices(): array
    {
        $out = [];
        foreach ($this->setup->voices() as $slot => $voice) {
            $out[$slot] = $voice === null ? null : ['id' => (int) $voice['id'], 'voice' => (string) $voice['external_voice_id'], 'name' => (string) $voice['name']];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function lines(string $kind, array $script): array
    {
        if ($kind === 'sample') {
            return array_map(static fn (string $s): array => ['position' => $s === 'A' ? 1 : 2, 'segment_id' => null, 'chapter_key' => 'sample', 'speaker' => $s, 'text' => self::SAMPLE_TEXT], ['A', 'B']);
        }
        $stmt = $this->db->pdo()->prepare('SELECT id, chapter_key, speaker, spoken_text FROM segments WHERE script_id = ? ORDER BY position, id');
        $stmt->execute([$script['id']]);
        $rules = $this->db->pdo()->query('SELECT phrase, speak_as, case_sensitive FROM pronunciation_rules WHERE enabled = 1 ORDER BY CHAR_LENGTH(phrase) DESC, id')->fetchAll();
        $lines = [];
        foreach ($stmt->fetchAll() as $i => $seg) {
            $lines[] = ['position' => $i + 1, 'segment_id' => (int) $seg['id'], 'chapter_key' => (string) $seg['chapter_key'], 'speaker' => (string) $seg['speaker'], 'text' => self::spoken((string) $seg['spoken_text'], $rules)];
        }
        return $lines;
    }

    /** Applies pronunciation rules and removes brackets that Eleven v4 would read as audio tags. */
    public static function spoken(string $text, array $rules): string
    {
        foreach ($rules as $rule) {
            $phrase = trim((string) $rule['phrase']);
            if ($phrase === '') {
                continue;
            }
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u' . (!empty($rule['case_sensitive']) ? '' : 'i');
            $text = (string) preg_replace_callback($pattern, static fn (): string => (string) $rule['speak_as'], $text);
        }
        $text = str_replace(['[', ']'], ['(', ')'], $text);
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    public function quote(array $run, string $kind): array
    {
        $runId = (int) $run['id'];
        $job = $this->job($runId, $kind);
        $round = $job === null ? 1 : (int) $job['round'] + 1;
        $reasons = [];
        if (!$this->eligible($run, $kind)) {
            $reasons[] = 'This run cannot start audio now.';
        }
        foreach (self::KINDS as $other) {
            if ($other !== $kind && ($this->job($runId, $other)['state'] ?? '') === 'active') {
                $reasons[] = 'Wait for the other audio on this run to finish.';
            }
        }
        $script = $this->script($run);
        $model = $this->setup->model('tts');
        $voices = $this->voices();
        $price = $this->setup->price('tts');
        $price = $price === null ? null : ['per_unit_micros' => (int) $price['per_unit_micros'], 'quantity' => (int) $price['quantity'], 'version' => (string) $price['pricing_version']];
        $format = (array) $this->settings->get('format');
        $gap = (int) round(max(0.0, min(2.0, (float) ($format['segment_gap_seconds'] ?? 0.35))) * 1000);

        $existing = $job === null ? [] : array_column($this->clips((int) $job['id']), null, 'position');
        $clips = [];
        $kept = 0;
        $reused = 0;
        foreach ($script === null ? [] : $this->lines($kind, $script) as $line) {
            $old = $existing[$line['position']] ?? null;
            if ($old !== null && $old['state'] === 'done' && $kind === 'mix') {
                $kept++;
                continue;
            }
            $voice = $voices[$line['speaker']]['voice'] ?? '';
            $hash = hash('sha256', implode('|', ['live-clip-v1', $line['text'], $voice, $model, ElevenLabsSpeech::FORMAT]));
            $chars = mb_strlen($line['text']);
            if ($chars === 0 || $chars > ElevenLabsSpeech::MAX_CHARS) {
                $reasons[] = 'Line ' . $line['position'] . ' is empty or too long to voice.';
            }
            $artifact = $this->reusable($hash);
            if ($artifact !== null) {
                $reused++;
            }
            $clips[] = $line + [
                'voice' => $voice,
                'hash' => $hash,
                'chars' => $chars,
                'artifact' => $artifact,
                'cost' => $artifact !== null || $price === null ? 0 : LiveDraftService::actualCost($price, $chars),
                'reserve' => $artifact !== null || $price === null ? 0 : SetupService::estimate($price['per_unit_micros'], $price['quantity'], $chars),
            ];
        }
        if (count($clips) + $kept > self::MAX_CLIPS) {
            $reasons[] = 'This script has too many lines to voice.';
        }
        $paid = array_values(array_filter($clips, static fn (array $c): bool => $c['artifact'] === null));
        $typical = array_sum(array_column($paid, 'cost'));
        $max = array_sum(array_column($paid, 'reserve'));
        $spend = $this->gate->spend($runId);
        $spent = $spend['committed'] + $spend['reserved'];
        $limit = $this->setup->budgets()['run']['limit'];
        $warning = false;
        if ($paid !== []) {
            $check = $this->gate->previewLiveAudio($runId, max(1, $max));
            foreach ($check['reasons'] as $code => $reason) {
                $reasons[] = $code === 'run_exceeded'
                    ? 'This audio would go over the per-run limit of ' . Money::gbpFromMicros((int) $limit) . ', counting the ' . Money::gbpFromMicros($spent) . ' this run has already spent.'
                    : str_replace('This call', 'This audio', $reason);
            }
            $warning = $check['warning'];
        }
        $plan = ['model' => $model, 'voices' => $voices, 'price' => $price, 'gap_ms' => $gap, 'script_id' => $script['id'] ?? 0];
        $token = hash_hmac('sha256', implode('|', ['audio', $kind, $run['public_id'], $round, json_encode([$plan, $clips])]), $this->appKey);
        $reasons = array_values(array_unique($reasons));
        return [
            'allowed' => $reasons === [],
            'reasons' => $reasons,
            'kind' => $kind,
            'round' => $round,
            'plan' => $plan,
            'clips' => $clips,
            'paid' => count($paid),
            'kept' => $kept,
            'reused' => $reused,
            'chars' => array_sum(array_column($paid, 'chars')),
            'typical_micros' => $typical,
            'max_micros' => $max,
            'spent_micros' => $spent,
            'run_limit' => $limit,
            'warning' => $warning,
            'token' => $token,
        ];
    }

    private function reusable(string $hash): ?int
    {
        $stmt = $this->db->pdo()->prepare("SELECT id, relative_path FROM artifacts WHERE kind = 'live_clip' AND input_hash = ? AND status = 'ready' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        return $row !== false && is_file($this->store->resolve((string) $row['relative_path'])) ? (int) $row['id'] : null;
    }

    /** @return array{ok:bool,error:?string} */
    public function confirm(array $run, string $kind, int $userId, string $token): array
    {
        $runId = (int) $run['id'];
        $pdo = $this->db->pdo();
        $lock = 'live_audio_' . $runId;
        if ((int) $pdo->query("SELECT GET_LOCK('{$lock}', 5)")->fetchColumn() !== 1) {
            return ['ok' => false, 'error' => 'Audio is already being started for this run.'];
        }
        try {
            $existing = $this->job($runId, $kind);
            if ($existing !== null && $existing['state'] === 'active') {
                return ['ok' => true, 'error' => null];
            }
            $quote = $this->quote($run, $kind);
            if (!$quote['allowed']) {
                return ['ok' => false, 'error' => implode(' ', $quote['reasons'])];
            }
            if (!hash_equals($quote['token'], $token)) {
                return ['ok' => false, 'error' => 'The estimate changed. Review the new estimate and confirm again.'];
            }
            $now = $this->db->now();
            $pdo->beginTransaction();
            try {
                $values = [$quote['round'], $userId, $now, $quote['typical_micros'], $quote['max_micros'], $quote['spent_micros'], self::json($quote['plan']), $now];
                if ($existing === null) {
                    $pdo->prepare("INSERT INTO live_audio (round, confirmed_by, confirmed_at, estimate_micros, ceiling_micros, spent_before_micros, plan_json, updated_at, run_id, kind, state) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')")
                        ->execute([...$values, $runId, $kind]);
                    $id = (int) $pdo->lastInsertId();
                } else {
                    $id = (int) $existing['id'];
                    $pdo->prepare("UPDATE live_audio SET round = ?, confirmed_by = ?, confirmed_at = ?, estimate_micros = ?, ceiling_micros = ?, spent_before_micros = ?, plan_json = ?, updated_at = ?, state = 'active', error_summary = NULL, result_json = NULL, artifact_id = NULL WHERE id = ?")
                        ->execute([...$values, $id]);
                }
                $upsert = $pdo->prepare("INSERT INTO live_audio_clips (audio_id, position, segment_id, chapter_key, speaker, spoken_text, voice, input_hash, characters, reserve_micros, state, round, artifact_id, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE spoken_text = VALUES(spoken_text), voice = VALUES(voice), input_hash = VALUES(input_hash), characters = VALUES(characters), reserve_micros = VALUES(reserve_micros), state = VALUES(state), round = VALUES(round), attempts = 0, provider_request_id = NULL, artifact_id = VALUES(artifact_id), error_summary = NULL, updated_at = VALUES(updated_at)");
                foreach ($quote['clips'] as $c) {
                    $upsert->execute([$id, $c['position'], $c['segment_id'], $c['chapter_key'], $c['speaker'], $c['text'], $c['voice'], $c['hash'], $c['chars'], $c['reserve'], $c['artifact'] === null ? 'pending' : 'done', $quote['round'], $c['artifact'], $now]);
                    if ($c['artifact'] !== null && $c['segment_id'] !== null) {
                        $this->attach($c['segment_id'], $c['artifact'], $quote['plan']['voices'][$c['speaker']]['id'] ?? null);
                    }
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            $this->audit->record($userId, 'live_audio.confirm', 'run', (string) $run['public_id'], [
                'kind' => $kind, 'round' => $quote['round'], 'clips' => $quote['paid'], 'characters' => $quote['chars'],
                'estimate_micros' => $quote['typical_micros'], 'ceiling_micros' => $quote['max_micros'], 'model' => $quote['plan']['model'],
            ]);
            return ['ok' => true, 'error' => null];
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('{$lock}')");
        }
    }

    private function attach(int $segmentId, int $artifactId, ?int $voiceId): void
    {
        $this->db->pdo()->prepare("UPDATE segments SET clip_artifact_id = ?, voice_id = ?, status = 'synthesised' WHERE id = ?")->execute([$artifactId, $voiceId, $segmentId]);
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Voices a few clips of confirmed audio, or joins them once all are done. */
    public function advance(array $run, string $kind): array
    {
        $runId = (int) $run['id'];
        $job = $this->job($runId, $kind);
        if ($job === null || $job['state'] !== 'active' || !FeedMode::isLiveFeeds($run) || $run['state'] === RunState::CANCELLED) {
            return $this->progress($runId, $kind);
        }
        $pdo = $this->db->pdo();
        $token = Uuid::v4();
        $lease = $pdo->prepare("UPDATE live_audio SET lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL 120 SECOND WHERE id = ? AND state = 'active' AND (lease_until IS NULL OR lease_until < UTC_TIMESTAMP(6))");
        $lease->execute([$token, $job['id']]);
        if ($lease->rowCount() !== 1) {
            return $this->progress($runId, $kind);
        }
        ignore_user_abort(true);
        @set_time_limit(100);
        try {
            $job = $this->job($runId, $kind);
            $started = microtime(true);
            for ($i = 0; $i < self::STEP_CLIPS; $i++) {
                if (!$this->step($job) || microtime(true) - $started > self::STEP_SECONDS) {
                    break;
                }
            }
        } catch (\UnexpectedValueException $e) {
            $this->fail($job, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->log('error', 'live_audio_failed', ['audio' => $job['id'], 'type' => $e::class]);
            $this->settleOpen($job);
            $this->fail($job, 'Audio stopped unexpectedly. Finished clips are kept and any open reservation is counted as spent.');
        } finally {
            $pdo->prepare('UPDATE live_audio SET lease_token = NULL, lease_until = NULL WHERE id = ? AND lease_token = ?')->execute([$job['id'], $token]);
        }
        return $this->progress($runId, $kind);
    }

    private function settleOpen(array $job): bool
    {
        $stmt = $this->db->pdo()->prepare("SELECT c.id, p.id AS request_id, p.predicted_cost_micros FROM live_audio_clips c JOIN provider_requests p ON p.id = c.provider_request_id WHERE c.audio_id = ? AND p.status = 'reserved'");
        $stmt->execute([$job['id']]);
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            $this->gate->settle((int) $row['request_id'], (int) $row['predicted_cost_micros'], ['assumed' => true, 'audio' => $job['kind']], 'Outcome of an ElevenLabs request is unknown; the reserved amount is counted as spent.');
            $this->clipState((int) $row['id'], 'failed', 'The outcome of this request is unknown.');
        }
        return $rows !== [];
    }

    /** @return bool Whether another clip can follow in this request. */
    private function step(array $job): bool
    {
        $pdo = $this->db->pdo();
        if ($this->settleOpen($job)) {
            throw new \UnexpectedValueException('The connection to ElevenLabs was interrupted while voicing a line. Its reserved cost is counted as spent and it was not sent again.');
        }
        $stmt = $pdo->prepare("SELECT * FROM live_audio_clips WHERE audio_id = ? AND state <> 'done' ORDER BY position LIMIT 1");
        $stmt->execute([$job['id']]);
        $clip = $stmt->fetch();
        if ($clip === false) {
            $this->assemble($job);
            return false;
        }
        if ($clip['state'] !== 'pending') {
            throw new \UnexpectedValueException('Audio could not continue.');
        }
        $plan = $job['plan'];
        $same = $this->reusable((string) $clip['input_hash']);
        if ($same !== null) {
            $pdo->prepare("UPDATE live_audio_clips SET state = 'done', artifact_id = ?, updated_at = ? WHERE id = ?")->execute([$same, $this->db->now(), $clip['id']]);
            if ($clip['segment_id'] !== null) {
                $this->attach((int) $clip['segment_id'], $same, $plan['voices'][$clip['speaker']]['id'] ?? null);
            }
            return true;
        }
        $price = $this->setup->price('tts');
        if ($this->setup->model('tts') !== $plan['model'] || $this->voices() !== $plan['voices'] || $price === null || $price['pricing_version'] !== $plan['price']['version']) {
            throw new \UnexpectedValueException('The voice model, voices or price changed after you confirmed. Review the estimate again.');
        }
        $key = $this->setup->credential('elevenlabs');
        if ($key === null) {
            throw new \UnexpectedValueException('The ElevenLabs API key is missing.');
        }
        $id = (int) $clip['id'];
        $reserve = (int) $clip['reserve_micros'];
        $attempt = (int) $clip['total_attempts'] + 1;
        $reserved = $this->gate->reserveLiveAudio((int) $job['run_id'], (int) $job['id'], 'live-audio:' . $id . ':' . $attempt, $reserve);
        if (!$reserved['allowed']) {
            throw new \UnexpectedValueException('Stopped before the next paid line. ' . implode(' ', $reserved['reasons']));
        }
        $requestId = (int) $reserved['request_id'];
        try {
            $pdo->prepare("UPDATE live_audio_clips SET state = 'sending', attempts = attempts + 1, total_attempts = ?, provider_request_id = ?, updated_at = ? WHERE id = ?")->execute([$attempt, $requestId, $this->db->now(), $id]);
        } catch (\Throwable $e) {
            $this->gate->release($requestId, 'ElevenLabs request was not sent.');
            throw $e;
        }

        $result = $this->speech->speak($key, $plan['model'], (string) $clip['voice'], (string) $clip['spoken_text']);
        $status = $result['status'];
        $line = 'Line ' . $clip['position'] . ': ';
        if ($status === 200) {
            $reported = $result['headers']['character-cost'] ?? $result['headers']['x-character-count'] ?? null;
            $chars = is_string($reported) && ctype_digit($reported) && (int) $reported > 0 ? (int) $reported : (int) $clip['characters'];
            $external = $result['headers']['request-id'] ?? null;
            if (is_string($external) && preg_match('/^[A-Za-z0-9_-]{1,120}$/', $external) === 1) {
                $pdo->prepare('UPDATE provider_requests SET external_request_id = ? WHERE id = ?')->execute([$external, $requestId]);
            }
            $usage = ['audio' => $job['kind'], 'characters' => $chars, 'text_characters' => (int) $clip['characters'], 'reported' => is_string($reported) && ctype_digit($reported)];
            $cost = LiveDraftService::actualCost($plan['price'], $chars);
            try {
                $type = strtolower($result['headers']['content-type'] ?? '');
                if ($type !== '' && !str_starts_with($type, 'audio/') && !str_starts_with($type, 'application/octet-stream')) {
                    throw new \UnexpectedValueException('ElevenLabs did not return audio.');
                }
                $mp3 = Mp3::parse($result['body']);
            } catch (\UnexpectedValueException $e) {
                $this->gate->settle($requestId, $cost, $usage, 'ElevenLabs returned unusable audio');
                $this->clipState($id, 'failed', $e->getMessage());
                throw new \UnexpectedValueException($line . $e->getMessage());
            }
            $artifact = $this->storeArtifact('live_clip', $mp3['frames'], $mp3['duration_ms'], (string) $clip['input_hash'], [
                'model' => $plan['model'], 'voice' => $clip['voice'], 'format' => ElevenLabsSpeech::FORMAT, 'channels' => $mp3['channels'], 'bitrate_kbps' => $mp3['bitrate'], 'sample_rate' => Mp3::SAMPLE_RATE,
            ]);
            $pdo->beginTransaction();
            try {
                $this->gate->settle($requestId, $cost, $usage, 'ElevenLabs speech used ' . number_format($chars) . ' characters');
                $pdo->prepare("UPDATE live_audio_clips SET state = 'done', artifact_id = ?, error_summary = NULL, updated_at = ? WHERE id = ?")->execute([$artifact, $this->db->now(), $id]);
                if ($clip['segment_id'] !== null) {
                    $this->attach((int) $clip['segment_id'], $artifact, $plan['voices'][$clip['speaker']]['id'] ?? null);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            return true;
        }

        $message = ElevenLabsSpeech::errorMessage($status, $result['body'], $key);
        if (!$result['sent'] || ($status >= 400 && $status < 500 && $status !== 408)) {
            $this->gate->release($requestId, 'ElevenLabs speech was not billed: ' . $message);
            $code = ElevenLabsError::parse($result['body'])->code;
            $retry = (!$result['sent'] || $status === 429) && !in_array($code, ['quota_exceeded', 'insufficient_credits'], true) && (int) $clip['attempts'] + 1 < self::MAX_ATTEMPTS;
            if ($retry) {
                $this->clipState($id, 'pending', $message);
                return false;
            }
            $this->clipState($id, 'failed', $message);
            throw new \UnexpectedValueException($line . $message . ' Nothing was charged for this line.');
        }
        $this->gate->settle($requestId, $reserve, ['assumed' => true, 'audio' => $job['kind']], 'ElevenLabs outcome unknown; reservation counted as spent.');
        $this->clipState($id, 'failed', $message);
        throw new \UnexpectedValueException($line . $message . ' It may have been billed, so its reserved cost is counted as spent and it was not retried.');
    }

    private function storeArtifact(string $kind, string $bytes, int $durationMs, string $inputHash, array $meta): int
    {
        $sha = hash('sha256', $bytes);
        $relative = $this->store->kindArtifactRelative($kind, $sha, 'mp3');
        $this->store->writeAtomic($relative, $bytes);
        $pdo = $this->db->pdo();
        $existing = $pdo->prepare('SELECT id FROM artifacts WHERE relative_path = ?');
        $existing->execute([$relative]);
        $id = $existing->fetchColumn();
        if ($id !== false) {
            $pdo->prepare("UPDATE artifacts SET status = 'ready' WHERE id = ?")->execute([$id]);
            return (int) $id;
        }
        $now = $this->db->now();
        $pdo->prepare("INSERT INTO artifacts (kind, relative_path, mime, byte_size, sha256, input_hash, duration_ms, meta_json, status, created_at, validated_at) VALUES (?, ?, 'audio/mpeg', ?, ?, ?, ?, ?, 'ready', ?, ?)")
            ->execute([$kind, $relative, strlen($bytes), $sha, $inputHash, $durationMs, self::json($meta + ['live' => true]), $now, $now]);
        return (int) $pdo->lastInsertId();
    }

    private function assemble(array $job): void
    {
        $pdo = $this->db->pdo();
        $clips = $this->clips((int) $job['id']);
        $now = $this->db->now();
        $runId = (int) $job['run_id'];
        if ($job['kind'] === 'sample') {
            $pdo->prepare("UPDATE live_audio SET state = 'done', updated_at = ? WHERE id = ?")->execute([$now, $job['id']]);
            $this->audit->record((int) $job['confirmed_by'], 'live_audio.complete', 'run', $this->publicRunId($runId), ['kind' => 'sample']);
            return;
        }
        $parsed = [];
        foreach ($clips as $clip) {
            $file = $this->artifact((int) $clip['artifact_id']);
            if ($file === null || hash_file('sha256', $file['path']) !== $file['sha256']) {
                $pdo->prepare("UPDATE artifacts SET status = 'invalid' WHERE id = ?")->execute([$clip['artifact_id']]);
                $this->clipState((int) $clip['id'], 'failed', 'The stored clip is missing or damaged.');
                throw new \UnexpectedValueException('The stored clip for line ' . $clip['position'] . ' is missing or damaged.');
            }
            $parsed[] = Mp3::parse((string) file_get_contents($file['path']));
        }
        $joined = Mp3::join($parsed, (int) $job['plan']['gap_ms']);
        $stmt = $pdo->prepare('SELECT script_json FROM scripts WHERE id = ?');
        $stmt->execute([$job['plan']['script_id']]);
        $script = json_decode((string) $stmt->fetchColumn(), true);
        $titles = array_column($script['chapters'], 'title', 'chapter_id');
        $chapters = [];
        foreach ($clips as $i => $clip) {
            $key = (string) $clip['chapter_key'];
            if (!isset($chapters[$key])) {
                $chapters[$key] = ['chapter_id' => $key, 'title' => $titles[$key] ?? $key, 'start_ms' => $joined['offsets'][$i][0]];
            }
            $chapters[$key]['end_ms'] = $joined['offsets'][$i][1];
        }
        $result = ['duration_ms' => $joined['duration_ms'], 'gap_ms' => $job['plan']['gap_ms'], 'chapters' => array_values($chapters), 'clips' => count($clips), 'bytes' => strlen($joined['bytes'])];
        $artifact = $this->storeArtifact('live_review_mix', $joined['bytes'], $joined['duration_ms'], hash('sha256', implode(',', array_column($clips, 'artifact_id')) . '|' . $job['plan']['gap_ms']), $result + ['mastered' => false]);
        $pdo->beginTransaction();
        try {
            $update = $pdo->prepare('UPDATE segments SET start_ms = ?, end_ms = ? WHERE id = ?');
            foreach ($clips as $i => $clip) {
                $update->execute([...$joined['offsets'][$i], $clip['segment_id']]);
            }
            $pdo->prepare("UPDATE live_audio SET state = 'done', artifact_id = ?, result_json = ?, updated_at = ? WHERE id = ?")->execute([$artifact, self::json($result), $now, $job['id']]);
            $progress = ['live_clips' => count($clips), 'live_duration_ms' => $joined['duration_ms'], 'feed_mode' => FeedMode::LIVE_FEEDS, 'note' => 'Unmastered review mix stored. Publication stays off.'];
            $pdo->prepare("INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state, error_summary, progress_json, started_at, finished_at) VALUES (?, 'synthesise', 'live_audio', 1, 'succeeded', ?, ?, ?, ?) ON DUPLICATE KEY UPDATE progress_json = VALUES(progress_json)")
                ->execute([$runId, $progress['note'], self::json($progress), $now, $now]);
            $pdo->prepare("UPDATE runs SET current_stage = 'synthesise', heartbeat_at = ? WHERE id = ?")->execute([$now, $runId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $this->audit->record((int) $job['confirmed_by'], 'live_audio.complete', 'run', $this->publicRunId($runId), ['kind' => 'mix', 'duration_ms' => $joined['duration_ms']]);
    }

    private function clipState(int $id, string $state, ?string $error): void
    {
        $this->db->pdo()->prepare('UPDATE live_audio_clips SET state = ?, error_summary = ?, updated_at = ? WHERE id = ?')->execute([$state, $error === null ? null : mb_substr($error, 0, 255), $this->db->now(), $id]);
    }

    private function fail(array $job, string $message): void
    {
        $message = mb_substr($message, 0, 255);
        $this->db->pdo()->prepare("UPDATE live_audio SET state = 'failed', error_summary = ?, updated_at = ? WHERE id = ? AND state = 'active'")->execute([$message, $this->db->now(), $job['id']]);
        $this->audit->record((int) $job['confirmed_by'], 'live_audio.fail', 'run', $this->publicRunId((int) $job['run_id']), ['kind' => $job['kind'], 'reason' => $message]);
    }

    private function publicRunId(int $runId): string
    {
        return (string) $this->db->pdo()->query('SELECT public_id FROM runs WHERE id = ' . $runId)->fetchColumn();
    }

    public function progress(int $runId, string $kind): array
    {
        $job = $this->job($runId, $kind);
        if ($job === null) {
            return ['state' => 'none', 'done' => 0, 'total' => 0, 'label' => ''];
        }
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(state = 'done'), 0) AS done FROM live_audio_clips WHERE audio_id = ?");
        $stmt->execute([$job['id']]);
        $row = $stmt->fetch();
        $done = (int) $row['done'];
        $total = (int) $row['total'];
        $label = match (true) {
            $job['state'] === 'done' => 'Audio ready.',
            $job['state'] === 'failed' => (string) $job['error_summary'],
            $done === $total => 'Joining the clips.',
            default => 'Voiced ' . $done . ' of ' . $total . ' lines.',
        };
        return ['state' => (string) $job['state'], 'done' => $done, 'total' => $total, 'label' => $label];
    }

    public function artifact(int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare("SELECT * FROM artifacts WHERE id = ? AND kind IN ('live_clip', 'live_review_mix') AND status = 'ready'");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $row['path'] = $this->store->resolve((string) $row['relative_path']);
        return is_file($row['path']) && filesize($row['path']) > 0 ? $row : null;
    }

    /** Money settled for this run's audio of one kind. */
    private function spent(int $runId, string $kind): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COALESCE(SUM(actual_cost_micros), 0) FROM provider_requests WHERE run_id = ? AND status = 'settled' AND JSON_UNQUOTE(JSON_EXTRACT(usage_json, '$.audio')) = ?");
        $stmt->execute([$runId, $kind]);
        return (int) $stmt->fetchColumn();
    }

    public function view(array $run): ?array
    {
        if ($this->script($run) === null) {
            return null;
        }
        $runId = (int) $run['id'];
        $out = ['mock' => $this->speech->isMock(), 'spend' => $this->gate->spend($runId)];
        foreach (self::KINDS as $kind) {
            $job = $this->job($runId, $kind);
            $out[$kind] = [
                'job' => $job,
                'eligible' => $this->eligible($run, $kind),
                'progress' => $this->progress($runId, $kind),
                'spent' => $job === null ? 0 : $this->spent($runId, $kind),
                'clips' => $job !== null && $kind === 'sample' ? $this->clips((int) $job['id']) : [],
            ];
        }
        return $out;
    }
}
