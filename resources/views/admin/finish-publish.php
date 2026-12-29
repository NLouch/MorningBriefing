<?php
$fj = $finish['job'] ?? null;
$pk = $fj['package'] ?? null;
$ep = $finish['episode'] ?? null;
?>
<h1>Publish episode</h1>
<?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if ($pk === null || !in_array($fj['state'], ['ready', 'published'], true)): ?>
    <p>This episode is not ready to publish.</p>
<?php elseif ($ep !== null && $ep['status'] === 'published'): ?>
    <p class="ok-text">This episode is already published. <a href="<?= $e($url('/episodes/' . $ep['public_id'])) ?>">Open the episode</a></p>
<?php else: ?>
<section class="setup-card">
    <h2><?= $e($pk['title']) ?></h2>
    <p><?= $e($pk['summary']) ?></p>
    <p>Publishing puts this episode on the Today page, the archive, its episode page and your private podcast feed, and marks its stories as reported.</p>
    <?php if (!$pk['audio']['mastered']): ?><p class="bad-text">This episode uses unmastered audio.</p><?php endif; ?>
    <?php if ($pk['artwork']['fallback']): ?><p class="muted-admin">This episode uses the branded fallback cover.</p><?php endif; ?>
    <?php if (!$feed_active): ?><p class="muted-admin">No podcast feed URL is active yet. You can create one on the <a href="<?= $e($url('/admin/feed')) ?>">Feed page</a>.</p><?php endif; ?>
    <form method="post" action="<?= $e($url('/admin/runs/' . $run['public_id'] . '/finish/publish')) ?>" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label>Reason <input name="reason" required maxlength="200" value="Reviewed and approved"></label>
        <label class="check"><input type="checkbox" name="confirm" value="1" required> <span>Publish this episode to listeners and the podcast feed</span></label>
        <button type="submit">Publish now</button>
    </form>
</section>
<?php endif; ?>
<p><a href="<?= $e($url('/admin/runs/' . $run['public_id'] . '#finish')) ?>">Back to the run inspector</a></p>
