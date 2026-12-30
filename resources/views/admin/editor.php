<?php $live = !empty($live_feeds); ?>
<?php $head = ['pen-nib', 'Editorial studio', 'Review the stories chosen for the latest run.']; include __DIR__ . '/page-header.php'; ?>
<?php if ($fixture): ?>
    <p class="alert alert-warning notice-admin">Fixture mode is on. Any cards below come from labelled synthetic feeds, not real news, and cannot become a published edition.</p>
<?php endif; ?>
<?php include __DIR__ . '/automatic-run.php'; ?>
<?php if ($live): ?><?php include __DIR__ . '/finish.php'; ?><?php include __DIR__ . '/live-audio.php'; ?><?php include __DIR__ . '/live-feeds.php'; ?><?php include __DIR__ . '/deal-filter.php'; ?><?php if (!empty($run['error_summary'])): ?><p class="alert alert-danger error"><?= $e($run['error_summary']) ?></p><?php endif; ?><?php endif; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error"><?= $e($error) ?></p><?php endif; ?>
<?php if (!$run): ?>
    <p class="empty empty-state">No run is available to review. Selection appears here after a run starts. Nothing is invented to fill the studio.</p>
<?php elseif ($cards === []): ?>
    <div class="run-meta"><span>Latest run <code><?= $e($run['public_id']) ?></code></span><?= \MorningBrief\Http\AdminUi::badge((string) $run['state']) ?><span class="muted-admin">at stage <?= $e($run['current_stage'] ?? '') ?></span></div>
    <?php if ($live): ?>
    <p class="empty empty-state">No live stories are stored for this run yet. <a href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>">Open the run inspector</a> for feed results and rejected articles.</p>
    <?php else: ?>
    <p class="empty empty-state">No story clusters are stored for this run yet. Enable a topic and a feed, then generate a run. Fixture research, a fixture script, fixture audio, fixture assembly, fixture artwork, a fixture package and fixture validation can follow. Fixture material is never published.</p>
    <?php include __DIR__ . '/fixture-preview.php'; ?>
    <?php endif; ?>
<?php else: ?>
    <div class="run-meta"><span>Run <code><?= $e($run['public_id']) ?></code> · <?= $e($run['local_date'] ?? '') ?></span><?= \MorningBrief\Http\AdminUi::badge((string) $run['state']) ?><span class="muted-admin">at <?= $e($run['current_stage'] ?? '') ?></span></div>
    <?php if ($live): ?>
    <p class="alert alert-info info-note">Included estimate: <?= (int) $estimated_seconds ?> seconds. <?php if (empty($live_draft['draft'])): ?>Manual include, exclude and reorder are stored as audit events. Hard exclusions and spoiler rules still win.<?php endif; ?> <a href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>">Open run inspector</a></p>
    <?php else: ?>
    <p class="alert alert-info info-note">Included estimate: <?= (int) $estimated_seconds ?> seconds. Manual include, exclude and reorder are stored as audit events. Hard exclusions still win. Fixture material is never published.</p>
    <?php include __DIR__ . '/fixture-preview.php'; ?>
    <?php endif; ?>
    <?php if ($live): ?><?php include __DIR__ . '/live-draft.php'; ?><?php endif; ?>
    <div class="section-title"><h2>Selected stories</h2><span class="badge rounded-pill status-badge tone-success"><?= count(array_filter($cards, static fn (array $c): bool => (int) $c['included'] === 1)) ?> of <?= count($cards) ?> included</span></div>
    <ol class="studio-list">
    <?php foreach ($cards as $card): ?>
        <li class="card studio-card<?= (int) $card['included'] ? ' is-included' : '' ?>">
            <header>
                <p class="kicker">Rank <?= (int) $card['rank'] ?> · <?= $e($card['classification']) ?> · score <?= $e((string) $card['score']) ?></p>
                <h2><?= $e($card['canonical_title']) ?></h2>
                <p class="badge-row"><?= \MorningBrief\Http\AdminUi::badge((int) $card['included'] ? 'ok' : 'off', (int) $card['included'] ? 'Included' : 'Not included') ?><?= !empty($card['reasons']['deal_filter']) ? \MorningBrief\Http\AdminUi::badge('promo', 'Deal or advert', 'warning') : '' ?><?= (int) $card['manual_override'] ? \MorningBrief\Http\AdminUi::badge('manual', 'Manual', 'info') : '' ?><?= \MorningBrief\Http\AdminUi::badge('time', (int) $card['target_seconds'] . 's', 'secondary') ?></p>
            </header>
            <?php if (!empty($card['breakdown'])): ?>
                <p class="muted-admin">Topic <?= (int) ($card['breakdown']['topic'] ?? 0) ?> · significance <?= (int) ($card['breakdown']['significance'] ?? 0) ?> · novelty <?= (int) ($card['breakdown']['novelty'] ?? 0) ?> · evidence <?= (int) ($card['breakdown']['evidence'] ?? 0) ?> · geo <?= (int) ($card['breakdown']['geo'] ?? 0) ?></p>
            <?php endif; ?>
            <?php foreach (($card['reasons']['reasons'] ?? []) as $reason): ?>
                <p><?= $e((string) $reason) ?></p>
            <?php endforeach; ?>
            <?php if ($live && !empty($card['summary'])): ?>
                <p class="live-summary"><?= $e($card['summary']) ?></p>
            <?php endif; ?>
            <?php if (!$live && !empty($card['claims'])): ?>
                <h3>Research claims</h3>
                <ul class="plain">
                    <?php foreach ($card['claims'] as $claim): ?>
                        <li>
                            <?= $e($claim['classification']) ?> · <?= $e($claim['status']) ?> · <?= $e($claim['text']) ?>
                            <?php if (!empty($claim['qualification'])): ?><span class="muted-admin"> <?= $e($claim['qualification']) ?></span><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <ul class="plain">
                <?php foreach ($card['articles'] as $article): ?>
                    <li>
                        <?= $e($article['publisher'] ?? '') ?> ·
                        <?php if ($live): ?>
                        <a href="<?= $e($article['original_url'] ?: $article['canonical_url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($article['title']) ?></a>
                        <?php else: ?>
                        <a href="<?= $e($article['canonical_url']) ?>" rel="noreferrer"><?= $e($article['title']) ?></a>
                        <?php endif; ?>
                        <?php if (!empty($article['published_at'])): ?> · <?= $e(substr((string) $article['published_at'], 0, 16)) ?><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (!empty($live_draft['draft'])): ?><p class="muted-admin">Stories are fixed for this live draft.</p><?php else: ?>
            <div class="studio-actions">
                <form method="post">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="selection_id" value="<?= (int) $card['id'] ?>">
                    <input type="hidden" name="action" value="<?= (int) $card['included'] ? 'exclude' : 'include' ?>">
                    <button class="btn btn-sm <?= (int) $card['included'] ? 'btn-outline-danger' : 'btn-primary' ?>" type="submit"><?= (int) $card['included'] ? 'Exclude' : 'Include' ?></button>
                </form>
                <form method="post">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="selection_id" value="<?= (int) $card['id'] ?>">
                    <input type="hidden" name="action" value="up">
                    <button type="submit" class="btn btn-sm btn-outline-secondary text-btn"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i> Move up</button>
                </form>
                <form method="post">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="selection_id" value="<?= (int) $card['id'] ?>">
                    <input type="hidden" name="action" value="down">
                    <button type="submit" class="btn btn-sm btn-outline-secondary text-btn"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i> Move down</button>
                </form>
            </div>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ol>
<?php endif; ?>
<?php if (!$live && !empty($script['segments'])): ?>
    <section class="card setup-card">
    <h2>Fixture script</h2>
    <p class="alert alert-warning notice-admin">This script is synthetic test material. It repeats stored claims only, and it cannot become a published edition.</p>
    <?php foreach ($script['segments'] as $segment): ?>
        <p><strong>Presenter <?= $e($segment['speaker_id']) ?></strong> · <?= $e($segment['chapter_id']) ?> · <?= (int) $segment['estimated_seconds'] ?>s<br><?= $e($segment['display_text']) ?></p>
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
        <p><strong>Presenter <?= $e($clip['speaker']) ?></strong> · <?= $e($clip['segment_key']) ?><br><?= $e($clip['display_text']) ?></p>
        <audio controls preload="none" src="<?= $e($url('/admin/clips/' . (int) $clip['clip_artifact_id'])) ?>">Your browser does not support audio playback.</audio>
    <?php endforeach; ?>
    </section>
<?php endif; ?>
