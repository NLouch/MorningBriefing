<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Artwork\EpisodeCover;
use MorningBrief\Domain\Artwork\FixtureCover;
use MorningBrief\Domain\Audio\Id3;
use MorningBrief\Domain\Audio\Mp3;
use MorningBrief\Domain\Package\EpisodePackage;
use MorningBrief\Domain\Package\PodcastFeed;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Domain\Pipeline\RunState;
use MorningBrief\Domain\Validation\EpisodeValidation;
use MorningBrief\Infrastructure\Adapters\CloudConvertMastering;
use MorningBrief\Infrastructure\Adapters\MetOfficeForecast;
use MorningBrief\Infrastructure\Adapters\OpenAiResponses;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Logger;
use MorningBrief\Infrastructure\Uuid;

/** Owner-confirmed finishing of a live episode: mastering, cover art, packaging and validation. */
final class FinishService
{
    public const MAX_ROUNDS = 5;
    public const IMAGE_ATTEMPTS = 2;
    public const KINDS = [
        'audio' => 'episode_audio', 'cover' => 'episode_cover', 'cover_1200' => 'episode_cover_1200', 'cover_600' => 'episode_cover_600',
        'chapters' => 'episode_chapters', 'transcript' => 'episode_transcript', 'vtt' => 'episode_vtt',
    ];
    private const STEPS = [
        'measure' => 'Sending the audio to CloudConvert to measure its loudness.',
        'measure_wait' => 'CloudConvert is measuring the loudness.',
        'master' => 'Sending the audio to CloudConvert for mastering.',
        'master_wait' => 'CloudConvert is mastering and checking the audio.',
        'image' => 'OpenAI is drawing the cover art. This can take a minute or two.',
        'compose' => 'Adding the branding to the cover.',
        'package' => 'Packaging the episode.',
        'validate' => 'Checking the finished episode.',
    ];
    private const WAIT_LIMIT = 1800;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly SetupService $setup,
        private readonly PaidCallGate $gate,
        private readonly LiveDraftService $drafts,
        private readonly LiveAudioService $audio,
        private readonly CloudConvertMastering $cloud,
        private readonly OpenAiResponses $openai,
        private readonly ArtifactStore $artifacts,
        private readonly PublishService $publish,
        private readonly Audit $audit,
        private readonly Logger $logger,
        private readonly string $appKey,
        private readonly string $appUrl,
        private readonly string $font,
    ) {
    }

    public function forRun(int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM live_finishes WHERE run_id = ?');
        $stmt->execute([$runId]);
        return self::decode($stmt->fetch());
    }

    public function forEpisode(int $episodeId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM live_finishes WHERE episode_id = ?');
        $stmt->execute([$episodeId]);
        return self::decode($stmt->fetch());
    }

    private static function decode(array|false $row): ?array
    {
        if ($row === false) {
            return null;
        }
        foreach (['plan', 'work', 'package', 'checks'] as $k) {
            $row[$k] = $row[$k . '_json'] === null ? null : json_decode((string) $row[$k . '_json'], true);
        }
        return $row;
    }

    private function mix(array $run): ?array
    {
        if (!FeedMode::isLiveFeeds($run) || $run['state'] !== RunState::AWAITING_APPROVAL) {
            return null;
        }
        $mix = $this->audio->job((int) $run['id'], 'mix');
        return $mix !== null && $mix['state'] === 'done' && $mix['artifact_id'] !== null && is_array($mix['result']) ? $mix : null;
    }

    public function eligible(array $run): bool
    {
        if ($this->mix($run) === null) {
            return false;
        }
        $job = $this->forRun((int) $run['id']);
        return $job === null || (in_array($job['state'], ['failed', 'invalid', 'ready'], true) && $job['episode_id'] === null && (int) $job['round'] < self::MAX_ROUNDS);
    }

    private function price(string $role): ?array
    {
        $p = $this->setup->price($role);
        return $p === null ? null : ['per_unit_micros' => (int) $p['per_unit_micros'], 'quantity' => (int) $p['quantity'], 'version' => (string) $p['pricing_version']];
    }

    /** @param array{audio?:string,art?:string} $choice */
    public function quote(array $run, array $choice = []): array
    {
        $runId = (int) $run['id'];
        $job = $this->forRun($runId);
        $round = $job === null ? 1 : (int) $job['round'] + 1;
        $audioMode = ($choice['audio'] ?? 'master') === 'unmastered' ? 'unmastered' : 'master';
        $artMode = ($choice['art'] ?? 'generate') === 'fallback' ? 'fallback' : 'generate';
        $reasons = [];
        $mix = $this->mix($run);
        if (!$this->eligible($run)) {
            $reasons[] = 'This run cannot be finished now.';
        } elseif ($this->publish->hasFixtureMaterial($runId)) {
            $reasons[] = 'This run contains test material and cannot be finished.';
        }
        $kept = $job['work'] ?? [];
        $keptMaster = $audioMode === 'master' && isset($kept['master']) && $this->artifacts->find((int) $kept['master']['artifact_id'], ['episode_master']) !== null ? $kept['master'] : null;
        $keptArt = $artMode === 'generate' && isset($kept['art']) && $this->artifacts->find((int) $kept['art']['artifact_id'], ['episode_art']) !== null ? $kept['art'] : null;

        $calls = [];
        $ccPrice = $this->price('cloudconvert');
        $imgPrice = $this->price('image');
        $model = $this->setup->model('image');
        $warning = false;
        if ($audioMode === 'master' && $keptMaster === null) {
            foreach (CloudConvertMastering::CREDITS as $phase => $credits) {
                $calls[] = [
                    'role' => 'cloudconvert', 'phase' => $phase, 'units' => $credits,
                    'typical_micros' => $ccPrice === null ? 0 : LiveDraftService::actualCost($ccPrice, $credits),
                    'max_micros' => $ccPrice === null ? 0 : SetupService::estimate($ccPrice['per_unit_micros'], $ccPrice['quantity'], $credits),
                ];
            }
        }
        if ($artMode === 'generate' && $keptArt === null) {
            if (!EpisodeCover::available()) {
                $reasons[] = 'This server\'s PHP has no GD image library, so generated art cannot be composited. Choose the branded fallback cover.';
            }
            $calls[] = [
                'role' => 'image', 'phase' => 'image', 'units' => 1,
                'typical_micros' => $imgPrice === null ? 0 : LiveDraftService::actualCost($imgPrice, 1),
                'max_micros' => $imgPrice === null ? 0 : SetupService::estimate($imgPrice['per_unit_micros'], $imgPrice['quantity'], 1),
            ];
        }
        foreach (['cloudconvert' => 'Mastering', 'image' => 'Cover art'] as $role => $label) {
            $roleCalls = array_filter($calls, static fn (array $c): bool => $c['role'] === $role);
            if ($roleCalls === []) {
                continue;
            }
            $check = $this->gate->previewFinish($role, $runId, max(1, array_sum(array_column($roleCalls, 'max_micros'))));
            foreach ($check['reasons'] as $code => $reason) {
                $reasons[] = str_starts_with($code, 'monthly') || str_starts_with($code, 'run') ? str_replace('This call', 'Finishing', $reason) : $label . ': ' . $reason;
            }
            $warning = $warning || $check['warning'];
        }
        $max = array_sum(array_column($calls, 'max_micros'));
        if ($max > 0) {
            $whole = $this->gate->previewFinish($calls[0]['role'], $runId, $max);
            foreach (['monthly_exceeded', 'run_exceeded'] as $code) {
                if (isset($whole['reasons'][$code])) {
                    $reasons[] = str_replace('This call', 'Finishing', $whole['reasons'][$code]);
                }
            }
            $warning = $warning || $whole['warning'];
        }
        $programme = (array) $this->settings->get('programme');
        $plan = [
            'audio' => $audioMode, 'art' => $artMode, 'mix_id' => (int) ($mix['artifact_id'] ?? 0), 'script_id' => (int) ($mix['plan']['script_id'] ?? 0),
            'region' => $this->setup->options('assembler')['region'], 'image_model' => $model,
            'image_size' => OpenAiResponses::IMAGE_SIZE, 'image_quality' => OpenAiResponses::IMAGE_QUALITY,
            'prices' => ['cloudconvert' => $ccPrice, 'image' => $imgPrice], 'calls' => $calls, 'programme' => $programme,
        ];
        $spend = $this->gate->spend($runId);
        $reasons = array_values(array_unique($reasons));
        return [
            'allowed' => $reasons === [], 'reasons' => $reasons, 'round' => $round, 'plan' => $plan,
            'kept' => array_filter(['master' => $keptMaster, 'art' => $keptArt]),
            'typical_micros' => array_sum(array_column($calls, 'typical_micros')), 'max_micros' => $max,
            'spent_micros' => $spend['committed'] + $spend['reserved'], 'warning' => $warning,
            'token' => hash_hmac('sha256', implode('|', ['finish', $run['public_id'], $round, json_encode([$plan, $keptMaster, $keptArt])]), $this->appKey),
        ];
    }

    /** @return array{ok:bool,error:?string} */
    public function confirm(array $run, int $userId, string $token, array $choice): array
    {
        $runId = (int) $run['id'];
        $pdo = $this->db->pdo();
        $lock = 'live_finish_' . $runId;
        if ((int) $pdo->query("SELECT GET_LOCK('{$lock}', 5)")->fetchColumn() !== 1) {
            return ['ok' => false, 'error' => 'Finishing is already being started for this run.'];
        }
        try {
            $existing = $this->forRun($runId);
            if ($existing !== null && $existing['state'] === 'active') {
                return ['ok' => true, 'error' => null];
            }
            $q = $this->quote($run, $choice);
            if (!$q['allowed']) {
                return ['ok' => false, 'error' => implode(' ', $q['reasons'])];
            }
            if (!hash_equals($q['token'], $token)) {
                return ['ok' => false, 'error' => 'The estimate changed. Review the new estimate and confirm again.'];
            }
            $work = $q['kept'] + ['episode' => $existing['work']['episode'] ?? ['public_id' => Uuid::v4(), 'guid' => Uuid::v4()]];
            $step = $q['plan']['audio'] === 'master' && !isset($work['master']) ? 'measure' : 'image';
            $now = $this->db->now();
            $values = [$q['round'], $step, $userId, $now, $q['typical_micros'], $q['max_micros'], $q['spent_micros'], EpisodePackage::json($q['plan']), EpisodePackage::json($work), $now];
            if ($existing === null) {
                $pdo->prepare("INSERT INTO live_finishes (round, step, confirmed_by, confirmed_at, estimate_micros, ceiling_micros, spent_before_micros, plan_json, work_json, updated_at, run_id, state) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')")
                    ->execute([...$values, $runId]);
            } else {
                $pdo->prepare("UPDATE live_finishes SET round = ?, step = ?, confirmed_by = ?, confirmed_at = ?, estimate_micros = ?, ceiling_micros = ?, spent_before_micros = ?, plan_json = ?, work_json = ?, updated_at = ?, state = 'active', error_summary = NULL, package_json = NULL, checks_json = NULL WHERE id = ?")
                    ->execute([...$values, $existing['id']]);
            }
            $this->audit->record($userId, 'finish.confirm', 'run', (string) $run['public_id'], [
                'round' => $q['round'], 'audio' => $q['plan']['audio'], 'art' => $q['plan']['art'],
                'estimate_micros' => $q['typical_micros'], 'ceiling_micros' => $q['max_micros'],
            ]);
            return ['ok' => true, 'error' => null];
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('{$lock}')");
        }
    }

    public function advance(array $run): array
    {
        $runId = (int) $run['id'];
        $job = $this->forRun($runId);
        if ($job === null || $job['state'] !== 'active' || !FeedMode::isLiveFeeds($run) || $run['state'] === RunState::CANCELLED) {
            return $this->progress($runId);
        }
        $pdo = $this->db->pdo();
        $token = Uuid::v4();
        $lease = $pdo->prepare("UPDATE live_finishes SET lease_token = ?, lease_until = UTC_TIMESTAMP(6) + INTERVAL 240 SECOND WHERE id = ? AND state = 'active' AND (lease_until IS NULL OR lease_until < UTC_TIMESTAMP(6))");
        $lease->execute([$token, $job['id']]);
        if ($lease->rowCount() !== 1) {
            return $this->progress($runId);
        }
        ignore_user_abort(true);
        @set_time_limit(220);
        try {
            $job = $this->forRun($runId);
            $this->step($job, $run);
        } catch (\UnexpectedValueException $e) {
            $this->settleOpen($runId);
            $this->fail($job, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->log('error', 'finish_failed', ['finish' => $job['id'], 'type' => $e::class, 'step' => $job['step']]);
            $this->settleOpen($runId);
            $this->fail($job, 'Finishing stopped unexpectedly. Finished parts are kept and any open reservation is counted as spent.');
        } finally {
            $pdo->prepare('UPDATE live_finishes SET lease_token = NULL, lease_until = NULL WHERE id = ? AND lease_token = ?')->execute([$job['id'], $token]);
        }
        return $this->progress($runId);
    }

    private function settleOpen(int $runId): void
    {
        $call = $this->forRun($runId)['work']['call'] ?? null;
        if (is_array($call)) {
            $this->gate->settle((int) $call['request_id'], (int) $call['reserve'], ['assumed' => true, 'finish' => $call['role']], 'Outcome of a finishing call is unknown; the reserved amount is counted as spent.');
        }
    }

    private function save(array &$job, string $step): void
    {
        $job['step'] = $step;
        $this->db->pdo()->prepare('UPDATE live_finishes SET step = ?, work_json = ?, updated_at = ? WHERE id = ?')
            ->execute([$step, EpisodePackage::json($job['work']), $this->db->now(), $job['id']]);
    }

    private function step(array $job, array $run): void
    {
        $call = $job['work']['call'] ?? null;
        if (is_array($call) && ($call['state'] ?? '') === 'sending') {
            $this->settleOpen((int) $job['run_id']);
            unset($job['work']['call']);
            if ($call['role'] === 'image') {
                $job['work']['art_error'] = 'The connection to OpenAI was interrupted.';
                $this->save($job, 'compose');
                return;
            }
            $this->save($job, $job['step']);
            throw new \UnexpectedValueException('The connection to CloudConvert was interrupted. Its reserved cost is counted as spent and it was not sent again.');
        }
        match ($job['step']) {
            'measure', 'master' => $this->startCloud($job),
            'measure_wait', 'master_wait' => $this->pollCloud($job),
            'image' => $this->image($job),
            'compose' => $this->compose($job),
            'package' => $this->package($job, $run),
            'validate' => $this->validate($job),
            default => throw new \UnexpectedValueException('Finishing could not continue.'),
        };
    }

    private function reserve(array &$job, string $role, string $phase, int $attempt = 1): array
    {
        $call = null;
        foreach ($job['plan']['calls'] as $c) {
            if ($c['phase'] === $phase) {
                $call = $c;
            }
        }
        if ($call === null) {
            throw new \UnexpectedValueException('This paid step was not confirmed.');
        }
        $price = $this->setup->price($role);
        $imageChanged = $role === 'image' && ($this->setup->model('image') !== $job['plan']['image_model']
            || (isset($job['plan']['image_size']) && $job['plan']['image_size'] !== OpenAiResponses::IMAGE_SIZE)
            || (isset($job['plan']['image_quality']) && $job['plan']['image_quality'] !== OpenAiResponses::IMAGE_QUALITY));
        if ($price === null || $price['pricing_version'] !== $job['plan']['prices'][$role]['version'] || $imageChanged) {
            throw new \UnexpectedValueException('The provider setup changed after you confirmed. Review the estimate again.');
        }
        $key = 'finish:' . $job['id'] . ':' . $job['round'] . ':' . $phase . ':' . $attempt;
        $r = $this->gate->reserveFinish($role, (int) $job['run_id'], (int) $job['id'], $key, $call['max_micros']);
        if (!$r['allowed']) {
            throw new \UnexpectedValueException('Stopped before the next paid step. ' . implode(' ', $r['reasons']));
        }
        $job['work']['call'] = ['role' => $role, 'phase' => $phase, 'request_id' => (int) $r['request_id'], 'reserve' => $call['max_micros'], 'state' => 'sending', 'started' => time(), 'attempt' => $attempt];
        try {
            $this->save($job, $job['step']);
        } catch (\Throwable $e) {
            $this->gate->release((int) $r['request_id'], 'Finishing call was not sent.');
            throw $e;
        }
        return $job['work']['call'];
    }

    private function startCloud(array $job): void
    {
        $phase = $job['step'];
        $key = $this->setup->credential('cloudconvert') ?? throw new \UnexpectedValueException('The CloudConvert API key is missing.');
        $mix = $this->audio->artifact($job['plan']['mix_id']) ?? throw new \UnexpectedValueException('The review mix is missing.');
        $call = $this->reserve($job, 'cloudconvert', $phase);
        $tag = 'mb-' . $job['id'] . '-' . $job['round'] . '-' . $phase;
        $r = $this->cloud->create($key, $job['plan']['region'], CloudConvertMastering::job($phase, $tag, $job['work']['measured'] ?? null));
        $id = $r['job']['id'] ?? null;
        if ($r['status'] >= 200 && $r['status'] < 300 && is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,120}$/', $id) === 1) {
            $job['work']['call'] = ['state' => 'waiting', 'job' => $id] + $call;
            $this->save($job, $phase . '_wait');
            $this->db->pdo()->prepare('UPDATE provider_requests SET external_request_id = ? WHERE id = ?')->execute([$id, $call['request_id']]);
            if (!$this->cloud->upload($r['job'], (string) $mix['path'])) {
                $this->cloud->delete($key, $job['plan']['region'], $id);
                $this->gate->settle($call['request_id'], $call['reserve'], ['assumed' => true, 'finish' => 'cloudconvert'], 'Upload to CloudConvert was interrupted; reservation counted as spent.');
                unset($job['work']['call']);
                $this->save($job, $job['step']);
                throw new \UnexpectedValueException('The audio could not be uploaded to CloudConvert.');
            }
            return;
        }
        unset($job['work']['call']);
        if (!$r['sent'] || ($r['status'] >= 400 && $r['status'] < 500 && $r['status'] !== 408)) {
            $this->gate->release($call['request_id'], 'CloudConvert job was not billed: ' . $r['message']);
            $this->save($job, $job['step']);
            throw new \UnexpectedValueException($r['message'] . ' Nothing was charged for this step.');
        }
        $this->gate->settle($call['request_id'], $call['reserve'], ['assumed' => true, 'finish' => 'cloudconvert'], 'CloudConvert outcome unknown; reservation counted as spent.');
        $this->save($job, $job['step']);
        throw new \UnexpectedValueException(($r['message'] ?: 'CloudConvert returned no job ID.') . ' Its reserved cost is counted as spent.');
    }

    private function pollCloud(array $job): void
    {
        $call = $job['work']['call'] ?? throw new \UnexpectedValueException('Finishing could not continue.');
        $region = $job['plan']['region'];
        $key = $this->setup->credential('cloudconvert') ?? throw new \UnexpectedValueException('The CloudConvert API key was removed.');
        $r = $this->cloud->show($key, $region, (string) $call['job']);
        $status = $r['job']['status'] ?? '';
        if ($r['status'] !== 200 || !in_array($status, ['finished', 'error'], true)) {
            if (in_array($r['status'], [401, 403, 404], true) || time() - (int) $call['started'] > self::WAIT_LIMIT) {
                $this->cloud->delete($key, $region, (string) $call['job']);
                throw new \UnexpectedValueException(($r['status'] >= 400 ? $r['message'] : 'CloudConvert did not finish the job.') . ' Its reserved cost is counted as spent.');
            }
            return;
        }
        $credits = CloudConvertMastering::credits($r['job']);
        $usage = ['finish' => 'cloudconvert', 'phase' => $call['phase'], 'credits' => $credits];
        $cost = LiveDraftService::actualCost($job['plan']['prices']['cloudconvert'], $credits);
        $close = function (array &$job) use ($call, $credits, $cost, $usage): void {
            if ($credits > 0) {
                $this->gate->settle($call['request_id'], $cost, $usage, 'CloudConvert used ' . $credits . ' credits');
            } else {
                $this->gate->release($call['request_id'], 'CloudConvert reported no credits used');
            }
            unset($job['work']['call']);
        };
        if ($status === 'error') {
            $close($job);
            $this->save($job, $job['step']);
            $why = CloudConvertMastering::jobError($r['job'], $key);
            throw new \UnexpectedValueException('CloudConvert could not process the audio' . ($why !== '' ? ' (' . $why . ')' : '') . '.');
        }
        if ($call['phase'] === 'measure') {
            $measured = CloudConvertMastering::parseMeasurement((string) (CloudConvertMastering::task($r['job'], 'measure')['result']['output'] ?? ''));
            $close($job);
            $this->cloud->delete($key, $region, (string) $call['job']);
            if ($measured === null) {
                $this->save($job, $job['step']);
                throw new \UnexpectedValueException('CloudConvert did not return a loudness measurement.');
            }
            $job['work']['measured'] = $measured;
            $this->save($job, 'master');
            return;
        }
        $bytes = $this->cloud->download($r['job']);
        if ($bytes === null) {
            $job['work']['call']['downloads'] = ($call['downloads'] ?? 0) + 1;
            $this->save($job, $job['step']);
            if ($job['work']['call']['downloads'] < 3) {
                return;
            }
            $close($job);
            $this->save($job, $job['step']);
            throw new \UnexpectedValueException('The mastered audio could not be downloaded from CloudConvert.');
        }
        $close($job);
        $this->save($job, $job['step']);
        $this->cloud->delete($key, $region, (string) $call['job']);
        $metrics = CloudConvertMastering::parseVerification((string) (CloudConvertMastering::task($r['job'], 'verify')['result']['output'] ?? ''));
        if ($metrics === null) {
            throw new \UnexpectedValueException('CloudConvert did not return the loudness check for the mastered audio.');
        }
        $mp3 = Mp3::parse($bytes);
        $mix = $this->audio->job((int) $job['run_id'], 'mix');
        if ($mp3['channels'] !== 1 || $mp3['bitrate'] !== 96 || !$mp3['cbr'] || abs($mp3['duration_ms'] - (int) $mix['result']['duration_ms']) > 1000) {
            throw new \UnexpectedValueException('The mastered audio is not mono 96 kbps CBR of the expected length.');
        }
        if (abs($metrics['lufs'] + 19) > EpisodeValidation::LUFS_TOLERANCE || $metrics['true_peak'] > CloudConvertMastering::MAX_TRUE_PEAK) {
            throw new \UnexpectedValueException('The mastered audio measured ' . $metrics['lufs'] . ' LUFS and ' . $metrics['true_peak'] . ' dBTP, outside the targets.');
        }
        $id = $this->artifacts->put('episode_master', 'mp3', 'audio/mpeg', $mp3['frames'], $metrics + ['measured' => $job['work']['measured']], $mp3['duration_ms']);
        $job['work']['master'] = ['artifact_id' => $id, 'duration_ms' => $mp3['duration_ms']] + $metrics;
        $this->save($job, 'image');
    }

    private function script(array $job): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT script_json FROM scripts WHERE id = ? AND run_id = ? AND status = 'live_draft'");
        $stmt->execute([$job['plan']['script_id'], $job['run_id']]);
        $script = json_decode((string) $stmt->fetchColumn(), true);
        if (!is_array($script) || empty($script['live'])) {
            throw new \UnexpectedValueException('The live script is missing.');
        }
        return $script;
    }

    private function image(array $job): void
    {
        if ($job['plan']['art'] !== 'generate' || isset($job['work']['art'])) {
            if ($job['plan']['art'] !== 'generate') {
                $job['work']['art_error'] = 'Chosen by the owner.';
            }
            $this->save($job, 'compose');
            return;
        }
        $key = $this->setup->credential('openai');
        $lead = $this->drafts->packets((int) $job['run_id'])[0] ?? null;
        $script = $this->script($job);
        $colors = FixtureCover::inputs($job['plan']['programme'], (string) $script['local_date']);
        $prompt = EpisodeCover::prompt((string) ($lead['headline'] ?? $script['title']), (string) ($lead['synopsis'] ?? $script['synopsis']), $colors['canvas'], $colors['accent']);
        $attempt = (int) ($job['work']['image_attempts'] ?? 0) + 1;
        try {
            if ($key === null) {
                throw new \UnexpectedValueException('The OpenAI API key is missing.');
            }
            $job['work']['image_attempts'] = $attempt;
            $call = $this->reserve($job, 'image', 'image', $attempt);
        } catch (\UnexpectedValueException $e) {
            $job['work']['art_error'] = $e->getMessage();
            $this->save($job, 'compose');
            return;
        }
        $model = $job['plan']['image_model'];
        $r = $this->openai->image($key, OpenAiResponses::imageRequest($model, $prompt, (string) ($job['plan']['image_size'] ?? OpenAiResponses::IMAGE_SIZE), (string) ($job['plan']['image_quality'] ?? OpenAiResponses::IMAGE_QUALITY)));
        unset($job['work']['call']);
        if ($r['status'] === 200) {
            $usage = is_array($r['json']['usage'] ?? null) ? $r['json']['usage'] : [];
            $this->gate->settle($call['request_id'], LiveDraftService::actualCost($job['plan']['prices']['image'], 1), [
                'finish' => 'image', 'images' => 1, 'input_tokens' => (int) ($usage['input_tokens'] ?? 0), 'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
            ], 'OpenAI generated one cover image');
            $b64 = $r['json']['data'][0]['b64_json'] ?? null;
            $bytes = is_string($b64) ? base64_decode($b64, true) : false;
            if (is_string($bytes) && EpisodeCover::usableArtwork($bytes)) {
                $mime = EpisodeCover::inspect($bytes)['mime'];
                $id = $this->artifacts->put('episode_art', substr($mime, 6), $mime, $bytes, ['model' => $model, 'prompt' => $prompt, 'usage' => $usage, 'size' => $job['plan']['image_size'] ?? OpenAiResponses::IMAGE_SIZE, 'quality' => $job['plan']['image_quality'] ?? OpenAiResponses::IMAGE_QUALITY]);
                $job['work']['art'] = ['artifact_id' => $id, 'model' => $model];
            } else {
                $job['work']['art_error'] = 'OpenAI returned an unusable image.';
            }
            $this->save($job, 'compose');
            return;
        }
        $message = OpenAiResponses::errorMessage($r['status'], $r['json']);
        if (!$r['sent'] || ($r['status'] >= 400 && $r['status'] < 500 && $r['status'] !== 408)) {
            $this->gate->release($call['request_id'], 'OpenAI image was not billed: ' . $message);
            if ((!$r['sent'] || ($r['status'] === 429 && ($r['json']['error']['code'] ?? '') !== 'insufficient_quota')) && $attempt < self::IMAGE_ATTEMPTS) {
                $this->save($job, 'image');
                return;
            }
        } else {
            $this->gate->settle($call['request_id'], $call['reserve'], ['assumed' => true, 'finish' => 'image'], 'OpenAI image outcome unknown; reservation counted as spent.');
        }
        $job['work']['art_error'] = $message;
        $this->save($job, 'compose');
    }

    private function compose(array $job): void
    {
        $script = $this->script($job);
        $programme = $job['plan']['programme'];
        $art = isset($job['work']['art']) ? $this->artifacts->bytes((int) $job['work']['art']['artifact_id'], ['episode_art']) : null;
        if ($art === null) {
            unset($job['work']['art']);
            $job['work']['art_error'] ??= 'The generated image is missing.';
        }
        $logoId = (int) ($programme['logo_id'] ?? 0);
        $logo = $logoId > 0 ? $this->artifacts->bytes($logoId, [BrandingService::KIND]) : null;
        $cover = EpisodeCover::compose($programme, (string) $script['title'], (string) $script['local_date'], $art, $logo, $this->font);
        $ext = $cover['mime'] === 'image/jpeg' ? 'jpg' : 'png';
        $meta = ['version' => EpisodeCover::VERSION, 'fallback' => $art === null, 'logo' => $logo !== null];
        $job['work']['cover'] = [
            'cover' => $this->artifacts->put(self::KINDS['cover'], $ext, $cover['mime'], $cover['cover'], $meta),
            'cover_1200' => $this->artifacts->put(self::KINDS['cover_1200'], $ext, $cover['mime'], $cover['thumb_1200'], $meta),
            'cover_600' => $this->artifacts->put(self::KINDS['cover_600'], $ext, $cover['mime'], $cover['thumb_600'], $meta),
            'mime' => $cover['mime'], 'size' => $cover['size'], 'logo' => $logo !== null,
        ];
        $this->save($job, 'package');
    }

    private function package(array $job, array $run): void
    {
        $runId = (int) $job['run_id'];
        $script = $this->script($job);
        $draft = $this->drafts->forRun($runId);
        $mix = $this->audio->job($runId, 'mix');
        $programme = $job['plan']['programme'];
        $work = $job['work'];
        $mastered = $job['plan']['audio'] === 'master';
        $source = $mastered ? $this->artifacts->bytes((int) $work['master']['artifact_id'], ['episode_master']) : null;
        if (!$mastered) {
            $file = $this->audio->artifact($job['plan']['mix_id']);
            $source = $file === null ? null : (string) file_get_contents($file['path']);
            if ($source !== null && hash('sha256', $source) !== $file['sha256']) {
                $source = null;
            }
        }
        if ($source === null) {
            throw new \UnexpectedValueException('The audio for this episode is missing or damaged.');
        }
        $mp3 = Mp3::parse($source);
        $duration = $mp3['duration_ms'];
        $chapters = EpisodePackage::chapters($mix['result']['chapters'], $script, $duration);
        $names = array_column($script['speakers'], 'display_name', 'id');
        $stmt = $this->db->pdo()->prepare('SELECT chapter_key, speaker, display_text, start_ms, end_ms, claim_ids_json FROM segments WHERE script_id = ? ORDER BY position, id');
        $stmt->execute([$job['plan']['script_id']]);
        $lines = [];
        foreach ($stmt->fetchAll() as $s) {
            $start = min((int) $s['start_ms'], $duration - 1);
            $lines[] = ['chapter_id' => (string) $s['chapter_key'], 'speaker' => (string) ($names[$s['speaker']] ?? $s['speaker']), 'text' => (string) $s['display_text'],
                'start_ms' => $start, 'end_ms' => max($start + 1, min((int) $s['end_ms'], $duration)), 'claim_ids' => json_decode((string) $s['claim_ids_json'], true) ?: []];
        }
        $weather = $script['weather'] ?? null;
        $fallback = !isset($work['art']);
        $disclosures = ['Narration is synthetic and the script was written with AI from the cited sources.'];
        if (!$fallback) {
            $disclosures[] = 'The cover art is an AI-generated illustration.';
        }
        if ($weather !== null) {
            $disclosures[] = 'Weather: ' . MetOfficeForecast::ATTRIBUTION . '.';
        }
        $title = (string) $script['title'];
        $show = (string) ($programme['name'] ?? 'The Morning Brief');
        $cover = $this->artifacts->bytes((int) $work['cover']['cover_600'], [self::KINDS['cover_600']]);
        $tag = Id3::tag(['title' => $title, 'show' => $show, 'artist' => implode(' and ', $names), 'date' => (string) $script['local_date'], 'comment' => implode(' ', $disclosures)], $chapters, $cover, $work['cover']['mime']);
        $ids = [
            'audio' => $this->artifacts->put(self::KINDS['audio'], 'mp3', 'audio/mpeg', $tag . $mp3['frames'], ['mastered' => $mastered], $duration),
            'cover' => $work['cover']['cover'], 'cover_1200' => $work['cover']['cover_1200'], 'cover_600' => $work['cover']['cover_600'],
            'chapters' => $this->artifacts->put(self::KINDS['chapters'], 'json', 'application/json+chapters', EpisodePackage::chaptersJson($chapters)),
            'transcript' => $this->artifacts->put(self::KINDS['transcript'], 'txt', 'text/plain; charset=utf-8', EpisodePackage::transcriptText($title, $chapters, $lines, $weather !== null ? MetOfficeForecast::ATTRIBUTION : null)),
            'vtt' => $this->artifacts->put(self::KINDS['vtt'], 'vtt', 'text/vtt; charset=utf-8', EpisodePackage::vtt($lines)),
        ];
        $files = [];
        foreach ($ids as $name => $id) {
            $row = $this->artifacts->find((int) $id, [self::KINDS[$name]]) ?? throw new \UnexpectedValueException('A packaged file could not be stored.');
            $files[$name] = ['id' => (int) $id, 'sha256' => (string) $row['sha256'], 'bytes' => (int) $row['byte_size'], 'mime' => (string) $row['mime']];
        }
        $format = (array) $this->settings->get('format');
        $package = [
            'schema' => EpisodePackage::VERSION, 'public_id' => $work['episode']['public_id'], 'guid' => $work['episode']['guid'],
            'title' => $title, 'summary' => (string) $script['synopsis'], 'local_date' => (string) $script['local_date'], 'show' => $show,
            'duration_ms' => $duration, 'script_id' => $job['plan']['script_id'],
            'min_minutes' => (int) ($draft['plan']['min_minutes'] ?? $format['min_minutes'] ?? 10), 'max_minutes' => (int) ($draft['plan']['max_minutes'] ?? 20),
            'audio' => ['mastered' => $mastered, 'source_ms' => (int) $mix['result']['duration_ms'], 'bitrate' => $mp3['bitrate'], 'channels' => $mp3['channels']]
                + ($mastered ? array_intersect_key($work['master'], array_flip(['lufs', 'true_peak', 'silence_seconds'])) : []),
            'artwork' => ['fallback' => $fallback, 'reason' => $fallback ? (string) ($work['art_error'] ?? '') : '', 'model' => $work['art']['model'] ?? null,
                'mime' => $work['cover']['mime'], 'size' => $work['cover']['size'], 'logo' => $work['cover']['logo']],
            'chapters' => $chapters, 'transcript' => $lines, 'segment_count' => count($script['segments']),
            'stories' => EpisodePackage::stories($this->drafts->packets($runId), $chapters),
            'weather' => $weather, 'disclosures' => $disclosures, 'files' => $files,
        ];
        $package['notes_html'] = EpisodePackage::notesHtml($package);
        $this->db->pdo()->prepare("UPDATE live_finishes SET package_json = ?, step = 'validate', updated_at = ? WHERE id = ?")
            ->execute([EpisodePackage::json($package), $this->db->now(), $job['id']]);
    }

    /** @return array<string, mixed> */
    public static function feedItem(array $package, string $publishedAt): array
    {
        return [
            'public_id' => $package['public_id'], 'guid' => $package['guid'], 'title' => $package['title'], 'summary' => $package['summary'],
            'notes' => $package['notes_html'], 'published_at' => $publishedAt, 'duration_ms' => (int) $package['duration_ms'],
            'bytes' => (int) $package['files']['audio']['bytes'], 'art' => $package['artwork']['mime'] === 'image/jpeg' ? 'artwork.jpg' : 'artwork.png',
        ];
    }

    /** Re-reads every file and runs the checks against a candidate feed. */
    public function check(array $package): array
    {
        $files = [];
        foreach ($package['files'] as $name => $f) {
            $files[$name] = $this->artifacts->bytes((int) $f['id'], [self::KINDS[$name] ?? '']);
        }
        $feed = PodcastFeed::build($this->appUrl, 'candidate', (array) $this->settings->get('programme'), [self::feedItem($package, $this->db->now())]);
        return EpisodeValidation::checks($package, $files, $feed, $this->appUrl);
    }

    private function validate(array $job): void
    {
        $checks = $this->check($job['package']);
        $ok = EpisodeValidation::passed($checks);
        $pdo = $this->db->pdo();
        $now = $this->db->now();
        $runId = (int) $job['run_id'];
        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM validation_checks WHERE run_id = ? AND check_key LIKE 'episode.%'")->execute([$runId]);
            $insert = $pdo->prepare('INSERT INTO validation_checks (run_id, check_key, severity, passed, details_json, checked_at) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($checks as $c) {
                $insert->execute([$runId, 'episode.' . $c['key'], $c['severity'], $c['passed'] ? 1 : 0, EpisodePackage::json(['label' => $c['label'], 'detail' => $c['detail']]), $now]);
            }
            $pdo->prepare('UPDATE live_finishes SET state = ?, checks_json = ?, error_summary = ?, updated_at = ? WHERE id = ?')
                ->execute([$ok ? 'ready' : 'invalid', EpisodePackage::json($checks), $ok ? null : 'Some checks failed, so this episode cannot be published.', $now, $job['id']]);
            $note = $ok ? 'Finished episode packaged and checked.' : 'Finished episode failed its checks.';
            $pdo->prepare("INSERT INTO stage_runs (run_id, stage_key, unit_key, attempt, state, error_summary, progress_json, started_at, finished_at) VALUES (?, 'validate', 'live_finish', 1, 'succeeded', ?, ?, ?, ?) ON DUPLICATE KEY UPDATE error_summary = VALUES(error_summary), progress_json = VALUES(progress_json)")
                ->execute([$runId, $note, EpisodePackage::json(['feed_mode' => FeedMode::LIVE_FEEDS, 'note' => $note]), $now, $now]);
            $pdo->prepare("UPDATE runs SET current_stage = 'validate', heartbeat_at = ? WHERE id = ?")->execute([$now, $runId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $this->audit->record((int) $job['confirmed_by'], $ok ? 'finish.complete' : 'finish.invalid', 'run', $this->publicRunId($runId), ['round' => (int) $job['round']]);
    }

    private function fail(array $job, string $message): void
    {
        $message = mb_substr($message, 0, 255);
        $this->db->pdo()->prepare("UPDATE live_finishes SET state = 'failed', error_summary = ?, updated_at = ? WHERE id = ? AND state = 'active'")->execute([$message, $this->db->now(), $job['id']]);
        $this->audit->record((int) $job['confirmed_by'], 'finish.fail', 'run', $this->publicRunId((int) $job['run_id']), ['reason' => $message]);
    }

    private function publicRunId(int $runId): string
    {
        return (string) $this->db->pdo()->query('SELECT public_id FROM runs WHERE id = ' . $runId)->fetchColumn();
    }

    public function progress(int $runId): array
    {
        $job = $this->forRun($runId);
        if ($job === null) {
            return ['state' => 'none', 'done' => 0, 'total' => 0, 'label' => ''];
        }
        $steps = array_keys(self::STEPS);
        $done = $job['state'] === 'active' ? (int) array_search($job['step'], $steps, true) : count($steps);
        return ['state' => (string) $job['state'], 'done' => $done, 'total' => count($steps),
            'label' => $job['state'] === 'active' ? (self::STEPS[$job['step']] ?? 'Working.') : (string) ($job['error_summary'] ?? 'Finished episode ready.')];
    }

    public function file(array $package, string $name): ?array
    {
        $id = (int) ($package['files'][$name]['id'] ?? 0);
        return $id > 0 && isset(self::KINDS[$name]) ? $this->artifacts->find($id, [self::KINDS[$name]]) : null;
    }

    public function view(array $run): ?array
    {
        if ($this->mix($run) === null) {
            return null;
        }
        $runId = (int) $run['id'];
        $job = $this->forRun($runId);
        $episode = null;
        if ($job !== null && $job['episode_id'] !== null) {
            $stmt = $this->db->pdo()->prepare('SELECT * FROM episodes WHERE id = ?');
            $stmt->execute([$job['episode_id']]);
            $episode = $stmt->fetch() ?: null;
        }
        $spent = $this->db->pdo()->prepare("SELECT COALESCE(SUM(actual_cost_micros), 0) FROM provider_requests WHERE run_id = ? AND status = 'settled' AND JSON_EXTRACT(usage_json, '$.finish') IS NOT NULL");
        $spent->execute([$runId]);
        return ['job' => $job, 'eligible' => $this->eligible($run), 'progress' => $this->progress($runId), 'episode' => $episode, 'spent' => (int) $spent->fetchColumn()];
    }

    public function isMock(): bool
    {
        return $this->cloud->isMock() || $this->openai->isMock();
    }
}
