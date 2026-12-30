<?php
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Package\EpisodePackage;
$fn = $finish ?? null;
if ($fn === null) { return; }
$fj = $fn['job'];
$fnUrl = $url('/admin/runs/' . $run['public_id'] . '/finish');
$fnMoney = static fn (int $m): string => $m > 0 && $m < 10000 ? 'under £0.01' : Money::gbpFromMicros((int) (round($m / 10000) * 10000));
$ep = $fn['episode'];
?>
<section class="card live-feeds live-draft live-audio" id="finish" aria-label="Finished episode">
    <p class="live-kicker"><?= $ep !== null ? ($ep['status'] === 'published' ? 'Finished episode · published' : 'Finished episode · unpublished') : 'Finished episode · not published' ?></p>
    <h2>Finished episode</h2>
    <?php if ($fj === null): ?>
        <p>Master the audio, make cover art and package the episode. You will see the cost before anything is spent, and publishing is a separate step.</p>
        <p><a class="btn btn-primary" href="<?= $e($fnUrl) ?>">Review finishing cost</a></p>
    <?php elseif ($fj['state'] === 'active'): ?>
        <form method="post" action="<?= $e($fnUrl . '/advance') ?>" class="live-draft-progress" data-live-audio>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <p role="status" aria-live="polite" data-live-draft-label><?= $e($fn['progress']['label']) ?></p>
            <progress max="<?= (int) $fn['progress']['total'] ?>" value="<?= (int) $fn['progress']['done'] ?>" aria-label="Finishing progress"></progress>
            <button type="submit" class="btn btn-outline-secondary text-btn">Continue</button>
        </form>
        <p class="muted-admin"><?= ($automatic['state'] ?? '') === 'active' ? 'The cron job is carrying this run forward. You can close this page.' : 'Keep this page open. If you leave, reopen the run inspector to continue.' ?></p>
    <?php elseif ($fj['state'] === 'failed'): ?>
        <p class="alert alert-danger error" role="alert"><?= $e((string) $fj['error_summary']) ?></p>
        <p>Spent on finishing <?= $e($fnMoney($fn['spent'])) ?>.</p>
        <?php if ($fn['eligible']): ?>
            <p class="page-actions"><a class="btn btn-primary" href="<?= $e($fnUrl . '?audio=' . $e($fj['plan']['audio']) . '&amp;art=' . $e($fj['plan']['art'])) ?>">Review cost to try again</a>
            <?php if ($fj['plan']['audio'] === 'master' && !isset($fj['work']['master'])): ?><a class="btn btn-outline-secondary text-btn" href="<?= $e($fnUrl . '?audio=unmastered&amp;art=' . $e($fj['plan']['art'])) ?>">Use the unmastered audio instead</a><?php endif; ?></p>
        <?php endif; ?>
    <?php else: $pk = $fj['package']; $file = static fn (string $n): string => $fnUrl . '/file/' . $n; ?>
        <div class="fixture-preview-body has-artwork">
            <figure class="fixture-artwork">
                <img src="<?= $e($file('cover_600')) ?>" width="600" height="600" alt="Cover art for <?= $e($pk['title']) ?>">
                <figcaption><?= $pk['artwork']['fallback'] ? 'Branded fallback cover' : 'Generated cover art' ?></figcaption>
            </figure>
            <div class="fixture-assembly">
                <h3><?= $e($pk['title']) ?></h3>
                <p><?= $e($pk['summary']) ?></p>
                <audio controls preload="metadata" id="finish-player" src="<?= $e($file('audio')) ?>">Your browser does not support audio playback.</audio>
                <p><?= $e(EpisodePackage::clock($pk['duration_ms'])) ?> · <?= $pk['audio']['mastered'] ? 'Mastered at ' . $e((string) $pk['audio']['lufs']) . ' LUFS, ' . $e((string) $pk['audio']['true_peak']) . ' dBTP' : '<strong class="bad-text">Unmastered audio</strong>' ?> · finishing spend <?= $e($fnMoney($fn['spent'])) ?></p>
                <p class="fixture-package-links">
                    <a href="<?= $e($file('audio')) ?>" download="episode.mp3">MP3</a>
                    <a href="<?= $e($file('cover')) ?>">Full cover</a>
                    <a href="<?= $e($file('chapters')) ?>">Chapters</a>
                    <a href="<?= $e($file('transcript')) ?>">Transcript</a>
                    <a href="<?= $e($file('vtt')) ?>">Captions</a>
                </p>
            </div>
        </div>
        <details class="fixture-details">
            <summary>Chapters and show notes</summary>
            <div class="finish-details">
                <ol class="live-audio-chapters">
                <?php foreach ($pk['chapters'] as $ch): ?>
                    <li><button type="button" class="btn btn-outline-secondary text-btn" data-seek="<?= (int) $ch['start_ms'] ?>" data-player="finish-player"><span class="live-time"><?= $e(EpisodePackage::clock($ch['start_ms'])) ?></span> <?= $e($ch['title']) ?></button></li>
                <?php endforeach; ?>
                </ol>
                <div class="show-notes"><?= $pk['notes_html'] ?></div>
            </div>
        </details>
        <?php $failed = count(array_filter($fj['checks'], static fn (array $c): bool => !$c['passed'] && $c['severity'] === 'error')); ?>
        <details class="fixture-details fixture-validation" <?= $failed > 0 ? 'open' : '' ?>>
            <summary class="fixture-check-summary <?= $failed > 0 ? 'is-fail' : 'is-pass' ?>"><?= $failed > 0 ? $failed . ' check' . ($failed === 1 ? '' : 's') . ' failed' : 'All required checks passed' ?></summary>
            <ul class="fixture-lines fixture-checks">
            <?php foreach ($fj['checks'] as $c): $cls = $c['passed'] ? 'is-pass' : ($c['severity'] === 'error' ? 'is-fail' : 'is-warn'); ?>
                <li class="<?= $cls ?>"><strong><?= $c['passed'] ? 'Pass' : ($c['severity'] === 'error' ? 'Fail' : 'Note') ?></strong><span><?= $e($c['label']) ?> · <?= $e($c['detail']) ?></span></li>
            <?php endforeach; ?>
            </ul>
        </details>
        <?php if ($ep !== null && $ep['status'] === 'published'): ?>
            <p class="alert alert-success ok-text">Published. <a href="<?= $e($url('/episodes/' . $ep['public_id'])) ?>">Open the episode</a> · <a href="<?= $e($url('/admin/episodes')) ?>">Manage episodes</a></p>
        <?php elseif ($ep !== null): ?>
            <p class="alert alert-secondary">This episode was unpublished. <a href="<?= $e($fnUrl . '/publish') ?>">Publish it again</a></p>
        <?php elseif ($fj['state'] === 'ready'): ?>
            <p class="page-actions"><a class="btn btn-primary" href="<?= $e($fnUrl . '/publish') ?>">Publish episode</a><?php if ($fn['eligible']): ?><a class="btn btn-outline-secondary text-btn" href="<?= $e($fnUrl . '?audio=' . $e($fj['plan']['audio']) . '&amp;art=' . $e($fj['plan']['art'])) ?>">Finish again</a><?php endif; ?></p>
        <?php else: ?>
            <p class="alert alert-danger error" role="alert"><?= $e((string) $fj['error_summary']) ?></p>
            <?php if ($fn['eligible']): ?><p><a class="btn btn-primary" href="<?= $e($fnUrl . '?audio=' . $e($fj['plan']['audio']) . '&amp;art=' . $e($fj['plan']['art'])) ?>">Finish again</a></p><?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</section>
