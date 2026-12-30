<?php use MorningBrief\Http\AdminUi; ?>
<?php $head = ['podcast', 'Episodes', 'Manage finished episodes and decide which ones listeners can hear.']; include __DIR__ . '/page-header.php'; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if (!empty($done)): ?><p class="alert alert-success ok-text" role="status" data-toast>The episode was unpublished.</p><?php endif; ?>
<?php if ($episodes === []): ?>
    <p class="empty empty-state">No finished episodes yet. Finish a live-feed run from its run inspector to see it here.</p>
<?php endif; ?>
<div class="row g-4">
<?php foreach ($episodes as $row):
    $runLink = $url('/admin/runs/' . $row['run_public_id']);
    $status = $row['status'] ?? $row['state'];
    $label = ['published' => 'Published', 'unpublished' => 'Unpublished', 'ready' => 'Ready to publish', 'active' => 'Finishing', 'failed' => 'Finishing failed', 'invalid' => 'Checks failed'][$status] ?? $status;
?>
<div class="col-xl-6">
<section class="card setup-card episode-admin h-100">
    <div class="episode-admin-top">
        <?php if (!empty($row['has_cover'])): ?><img src="<?= $e($runLink . '/finish/file/cover_600') ?>" width="96" height="96" alt="" loading="lazy"><?php else: ?><span class="episode-admin-blank"><?= AdminUi::icon('podcast') ?></span><?php endif; ?>
        <div>
            <h2><?= $e($row['title']) ?></h2>
            <p class="muted-admin mb-2"><?= $e($row['local_date']) ?><?= !empty($row['duration_ms']) ? ' · ' . $e(\MorningBrief\Domain\Package\EpisodePackage::clock((int) $row['duration_ms'])) : '' ?></p>
            <?= AdminUi::badge((string) $status, $label) ?>
        </div>
    </div>
    <p class="page-actions mb-0">
        <a class="btn btn-outline-secondary text-btn" href="<?= $e($runLink . '#finish') ?>"><?= AdminUi::icon('magnifying-glass') ?> Run inspector</a>
        <?php if ($status === 'published'): ?><a class="btn btn-outline-secondary text-btn" href="<?= $e($url('/episodes/' . $row['episode_public_id'])) ?>"><?= AdminUi::icon('headphones') ?> Open episode</a><?php endif; ?>
        <?php if ($status === 'ready' || $status === 'unpublished'): ?><a class="btn btn-primary" href="<?= $e($runLink . '/finish/publish') ?>"><?= AdminUi::icon('paper-plane') ?> <?= $status === 'ready' ? 'Publish' : 'Publish again' ?></a><?php endif; ?>
    </p>
    <?php if ($status === 'published'): ?>
    <details class="danger-zone">
        <summary>Unpublish</summary>
        <form method="post" class="stack">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="episode" value="<?= $e($row['episode_public_id']) ?>">
            <label>Reason <input class="form-control" name="reason" maxlength="200" required><small class="form-text">Kept in the audit log.</small></label>
            <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Remove this episode from the listener site and the podcast feed</span></label>
            <button type="submit" class="btn btn-outline-danger">Unpublish episode</button>
        </form>
    </details>
    <?php endif; ?>
</section>
</div>
<?php endforeach; ?>
</div>
