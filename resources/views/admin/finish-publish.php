<?php
$fj = $finish['job'] ?? null;
$pk = $fj['package'] ?? null;
$ep = $finish['episode'] ?? null;
?>
<?php $head = ['paper-plane', 'Publish episode', 'Review the finished episode one last time before listeners hear it.']; include __DIR__ . '/page-header.php'; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if ($pk === null || !in_array($fj['state'], ['ready', 'published'], true)): ?>
    <p class="empty empty-state">This episode is not ready to publish.</p>
<?php elseif ($ep !== null && $ep['status'] === 'published'): ?>
    <p class="alert alert-success ok-text">This episode is already published. <a href="<?= $e($url('/episodes/' . $ep['public_id'])) ?>">Open the episode</a></p>
<?php else: ?>
<section class="card setup-card">
    <div class="publish-preview"><img src="<?= $e($url('/admin/runs/' . $run['public_id'] . '/finish/file/cover_600')) ?>" width="160" height="160" alt=""><div><h2><?= $e($pk['title']) ?></h2>
    <p><?= $e($pk['summary']) ?></p></div></div>
    <p>Publishing puts this episode on the Today page, the archive, its episode page and your private podcast feed, and marks its stories as reported.</p>
    <?php if (!$pk['audio']['mastered']): ?><p class="bad-text">This episode uses unmastered audio.</p><?php endif; ?>
    <?php if ($pk['artwork']['fallback']): ?><p class="muted-admin">This episode uses the branded fallback cover.</p><?php endif; ?>
    <?php if (!$feed_active): ?><p class="muted-admin">No podcast feed URL is active yet. You can create one on the <a href="<?= $e($url('/admin/feed')) ?>">Feed page</a>.</p><?php endif; ?>
    <form method="post" action="<?= $e($url('/admin/runs/' . $run['public_id'] . '/finish/publish')) ?>" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label>Reason <input class="form-control" name="reason" required maxlength="200" value="Reviewed and approved"><small class="form-text">Recorded in the audit log.</small></label>
        <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Publish this episode to listeners and the podcast feed</span></label>
        <button class="btn btn-primary" type="submit">Publish now</button>
    </form>
</section>
<?php endif; ?>
<p><a class="btn btn-outline-secondary" href="<?= $e($url('/admin/runs/' . $run['public_id'] . '#finish')) ?>">Back to the run inspector</a></p>
