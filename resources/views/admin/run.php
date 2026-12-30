<?php $live = !empty($live_feeds); ?>
<?php $head = ['magnifying-glass-chart', 'Run inspector', 'Follow one production run from news gathering to the finished episode.']; include __DIR__ . '/page-header.php'; ?>
<div class="run-meta"><a class="btn btn-sm btn-outline-secondary" href="<?= $e($url('/admin/runs')) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> All runs</a><code><?= $e($run['public_id']) ?></code><?= \MorningBrief\Http\AdminUi::badge((string) $run['state']) ?></div>
<?php if (!empty($run['error_summary'])): ?><p class="alert alert-danger error"><?= $e($run['error_summary']) ?></p><?php endif; ?>
<?php include __DIR__ . '/automatic-run.php'; ?>
<?php if ($live): ?><?php include __DIR__ . '/finish.php'; ?><?php include __DIR__ . '/live-audio.php'; ?><?php endif; ?>
<?php include __DIR__ . ($live ? '/live-feeds.php' : '/fixture-preview.php'); ?>
<?php if ($live): ?><?php include __DIR__ . '/deal-filter.php'; ?><?php endif; ?>
<?php if ($live): ?><?php include __DIR__ . '/live-draft.php'; ?><?php endif; ?>
<section class="card setup-card">
<h2><i class="fa-solid fa-route" aria-hidden="true"></i> Stages</h2>
<p class="card-hint">Each step this run has taken so far.</p>
<?php if ($stages === []): ?><p class="empty empty-state">No stages have started yet.</p><?php endif; ?>
<ol class="timeline">
<?php foreach ($stages as $stage): ?>
    <li class="tone-<?= \MorningBrief\Http\AdminUi::tone((string) $stage['state']) ?>">
        <strong><?= $e(\MorningBrief\Http\AdminUi::label((string) $stage['stage_key'])) ?></strong>
        <?= \MorningBrief\Http\AdminUi::badge((string) $stage['state']) ?>
        <?php if (!empty($stage['error_summary'])): ?><em><?= $e($stage['error_summary']) ?></em><?php endif; ?>
        <?php
            $progress = json_decode((string) ($stage['progress_json'] ?? ''), true);
        ?>
        <?php if (is_array($progress)): ?>
            <p class="muted-admin">
                <?php if (isset($progress['articles'])): ?>articles <?= (int) $progress['articles'] ?><?php endif; ?>
                <?php if (isset($progress['rejected'])): ?> · rejected <?= (int) $progress['rejected'] ?><?php endif; ?>
                <?php if (isset($progress['clusters'])): ?>clusters <?= (int) $progress['clusters'] ?><?php endif; ?>
                <?php if (isset($progress['included'])): ?> · included <?= (int) $progress['included'] ?><?php endif; ?>
                <?php if (isset($progress['researched'])): ?>research packets <?= (int) $progress['researched'] ?><?php endif; ?>
                <?php if (isset($progress['segments'])): ?>script segments <?= (int) $progress['segments'] ?><?php endif; ?>
                <?php if (isset($progress['live_clips'])): ?>review audio clips <?= (int) $progress['live_clips'] ?><?php endif; ?>
                <?php if (isset($progress['clips'])): ?> · fixture clips <?= (int) $progress['clips'] ?><?php endif; ?>
                <?php if (isset($progress['duration_ms']) && isset($progress['assembly_artifact_id'])): ?>fixture assembly <?= (int) $progress['duration_ms'] ?>ms<?php endif; ?>
                <?php if (isset($progress['artwork_artifact_id'], $progress['width'], $progress['height'])): ?>fixture artwork <?= (int) $progress['width'] ?>×<?= (int) $progress['height'] ?><?php endif; ?>
                <?php if (isset($progress['package_artifact_id'])): ?>fixture package · <?= (int) ($progress['chapters'] ?? 0) ?> chapters · <?= (int) ($progress['transcript_lines'] ?? 0) ?> transcript lines<?php endif; ?>
                <?php if (isset($progress['validation_artifact_id'])): ?>fixture checks passed <?= (int) ($progress['checks_passed'] ?? 0) ?> of <?= (int) ($progress['checks_total'] ?? 0) ?><?php endif; ?>
            </p>
        <?php endif; ?>
    </li>
<?php endforeach; ?>
</ol>
</section>
<?php if ($live && !empty($selections)): ?>
    <div class="section-title"><h2>Live stories</h2><a class="btn btn-sm btn-outline-primary" href="<?= $e($url('/admin/editor')) ?>">Open editorial studio</a></div>
    <ol class="studio-list">
    <?php foreach ($selections as $card): ?>
        <li class="card studio-card">
            <p class="kicker">Rank <?= (int) $card['rank'] ?> · score <?= $e((string) $card['score']) ?> · <?= (int) $card['included'] ? 'Included' : 'Not included' ?><?= !empty($card['reasons']['deal_filter']) ? ' · Deal or advert' : '' ?><?= isset($card['reasons']['memory']) ? ' · ' . ($card['classification'] === 'update' ? 'Update' : 'Already covered') : '' ?></p>
            <h2><?= $e($card['canonical_title']) ?></h2>
            <?php if (!empty($card['reasons']['reasons'][0])): ?><p class="muted-admin"><?= $e((string) $card['reasons']['reasons'][0]) ?></p><?php endif; ?>
            <ul class="plain">
                <?php foreach ($card['articles'] as $article): ?>
                    <li><?= $e($article['publisher'] ?? '') ?> · <a href="<?= $e($article['original_url'] ?: $article['canonical_url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($article['title']) ?></a><?php if (!empty($article['published_at'])): ?> · <?= $e(substr((string) $article['published_at'], 0, 16)) ?> UTC<?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        </li>
    <?php endforeach; ?>
    </ol>
<?php endif; ?>
<?php if (!empty($rejections)): ?>
    <details class="card setup-card">
    <summary><strong>Ingest rejections</strong> <span class="summary-badges"><span class="badge rounded-pill status-badge tone-secondary"><?= count($rejections) ?></span></span></summary>
    <p class="card-hint">Articles that were left out while collecting feeds.</p>
    <ul class="plain rejection-list">
        <?php foreach ($rejections as $rejection): ?>
            <li><?= $e($rejection['reason']) ?><?php if (!empty($rejection['scope'])): ?> · <?= $e($rejection['scope']) ?><?php endif; ?> · <?= $e($rejection['title_redacted'] ?? '') ?></li>
        <?php endforeach; ?>
    </ul>
    </details>
<?php endif; ?>
<?php if (!$live && !empty($selections)): ?>
    <p><a class="btn btn-sm btn-outline-primary" href="<?= $e($url('/admin/editor')) ?>">Open editorial studio</a></p>
    <?php foreach ($selections as $card): ?>
        <?php if (empty($card['claims'])) { continue; } ?>
        <section class="card setup-card">
        <h2><?= $e($card['canonical_title']) ?></h2>
        <ul class="plain">
            <?php foreach ($card['claims'] as $claim): ?>
                <li><?= $e($claim['classification']) ?> · <?= $e($claim['status']) ?> · <?= $e($claim['text']) ?></li>
            <?php endforeach; ?>
        </ul>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
<?php if (!$live && !empty($script['segments'])): ?>
    <section class="card setup-card">
    <h2>Fixture script</h2>
    <?php foreach ($script['segments'] as $segment): ?>
        <p><strong>Presenter <?= $e($segment['speaker_id']) ?></strong> · <?= $e($segment['display_text']) ?></p>
    <?php endforeach; ?>
    </section>
<?php endif; ?>
<?php
    $playable = array_values(array_filter($clips ?? [], static fn (array $clip): bool => !empty($clip['clip_artifact_id'])));
?>
<?php if (!$live && $playable !== []): ?>
    <section class="card setup-card">
    <h2>Fixture audio</h2>
    <p class="alert alert-warning notice-admin">These clips are labelled fixture tones, not speech. They cannot become a published edition.</p>
    <?php foreach ($playable as $clip): ?>
        <p><strong>Presenter <?= $e($clip['speaker']) ?></strong> · <?= $e($clip['display_text']) ?></p>
        <audio controls preload="none" src="<?= $e($url('/admin/clips/' . (int) $clip['clip_artifact_id'])) ?>">Your browser does not support audio playback.</audio>
    <?php endforeach; ?>
    </section>
<?php endif; ?>
