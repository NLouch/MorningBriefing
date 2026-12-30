<?php
use MorningBrief\Domain\Budget\Money;
$la = $live_audio ?? null;
if ($la === null) { return; }
$laMoney = static fn (int $m): string => $m > 0 && $m < 10000 ? 'under £0.01' : Money::gbpFromMicros((int) (round($m / 10000) * 10000));
$clock = static fn (int $ms): string => sprintf('%d:%02d', intdiv($ms, 60000), intdiv($ms % 60000, 1000));
$laUrl = $url('/admin/runs/' . $run['public_id'] . '/live-audio/');
$hosts = $live_draft['draft']['plan']['hosts'] ?? ['A' => 'Presenter A', 'B' => 'Presenter B'];
$mix = $la['mix'];
$sample = $la['sample'];
$progress = static function (string $kind, array $a) use ($e, $laUrl, $csrf): void { ?>
    <form method="post" action="<?= $e($laUrl . $kind . '/advance') ?>" class="live-draft-progress" data-live-audio>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <p role="status" aria-live="polite" data-live-draft-label><?= $e($a['progress']['label']) ?></p>
        <progress max="<?= max(1, (int) $a['progress']['total']) ?>" value="<?= (int) $a['progress']['done'] ?>" aria-label="Audio progress"></progress>
        <button type="submit" class="btn btn-outline-secondary text-btn">Continue</button>
    </form>
    <p class="muted-admin"><?= ($automatic['state'] ?? '') === 'active' ? 'The cron job is carrying this run forward. You can close this page.' : 'Keep this page open. Finished clips are kept, so you can come back and continue.' ?></p>
<?php };
$busy = ($mix['job']['state'] ?? '') === 'active' || ($sample['job']['state'] ?? '') === 'active';
?>
<section class="card live-feeds live-draft live-audio" id="live-audio" aria-label="Review audio">
    <p class="live-kicker">Unmastered review mix · not published</p>
    <h2>Review audio</h2>
    <?php $mj = $mix['job']; if ($mj === null): ?>
        <p>Voice this live draft with ElevenLabs and listen to it as one file. You will see the cost before anything is spent.</p>
        <?php if (!$busy): ?><p><a class="btn btn-primary" href="<?= $e($laUrl . 'mix') ?>">Review audio cost</a></p><?php endif; ?>
    <?php elseif ($mj['state'] === 'active'): ?>
        <?php $progress('mix', $mix); ?>
    <?php elseif ($mj['state'] === 'failed'): ?>
        <p class="alert alert-danger error" role="alert"><?= $e((string) $mj['error_summary']) ?></p>
        <p><?= (int) $mix['progress']['done'] ?> of <?= (int) $mix['progress']['total'] ?> clips are finished and kept. Spent on audio <?= $e($laMoney($mix['spent'])) ?>.</p>
        <?php if ($mix['eligible'] && !$busy): ?><p><a class="btn btn-primary" href="<?= $e($laUrl . 'mix') ?>">Review cost to retry the remaining lines</a></p><?php endif; ?>
    <?php else: $res = $mj['result']; ?>
        <audio controls preload="metadata" id="live-audio-player" src="<?= $e($url('/admin/live-audio/' . (int) $mj['artifact_id'] . '.mp3')) ?>">Your browser does not support audio playback.</audio>
        <p>Duration <?= $e($clock((int) $res['duration_ms'])) ?> · <?= (int) $res['clips'] ?> clips · audio spend <?= $e($laMoney($mix['spent'])) ?> · run total <?= $e($laMoney((int) $la['spend']['committed'])) ?></p>
        <p class="muted-admin">Voiced with <?= $e($mj['plan']['model']) ?> and joined with <?= (int) $res['gap_ms'] ?> ms gaps. Loudness has not been mastered.</p>
        <ol class="live-audio-chapters">
        <?php foreach ($res['chapters'] as $ch): ?>
            <li><button type="button" class="btn btn-outline-secondary text-btn" data-seek="<?= (int) $ch['start_ms'] ?>"><span class="live-time"><?= $e($clock((int) $ch['start_ms'])) ?></span> <?= $e($ch['title']) ?></button></li>
        <?php endforeach; ?>
        </ol>
    <?php endif; ?>

    <?php if (($mj['state'] ?? '') !== 'active'): $sj = $sample['job']; ?>
    <div class="live-sample">
        <h3>Voice sample</h3>
        <?php if ($sj !== null && $sj['state'] === 'active'): ?>
            <?php $progress('sample', $sample); ?>
        <?php else: ?>
            <?php if ($sj !== null && $sj['state'] === 'failed'): ?><p class="alert alert-danger error" role="alert"><?= $e((string) $sj['error_summary']) ?></p><?php endif; ?>
            <?php foreach ($sample['clips'] as $c): if ($c['state'] !== 'done') { continue; } ?>
                <div class="live-sample-clip">
                    <strong><?= $e($hosts[$c['speaker']]) ?></strong> <span class="muted-admin">· <?= $e($sj['plan']['voices'][$c['speaker']]['name'] ?? '') ?></span>
                    <audio controls preload="none" src="<?= $e($url('/admin/live-audio/' . (int) $c['artifact_id'] . '.mp3')) ?>"></audio>
                </div>
            <?php endforeach; ?>
            <?php if ($sample['spent'] > 0): ?><p class="muted-admin">Sample spend <?= $e($laMoney($sample['spent'])) ?></p><?php endif; ?>
            <?php if ($sample['eligible']): ?>
                <p><a class="btn btn-sm btn-outline-secondary" href="<?= $e($laUrl . 'sample') ?>"><?= $sj === null ? 'Hear a short sample of both voices' : 'Make a new voice sample' ?></a></p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</section>
