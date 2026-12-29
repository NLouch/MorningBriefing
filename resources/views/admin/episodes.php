<h1>Episodes</h1>
<?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if (!empty($done)): ?><p class="ok-text" role="status">The episode was unpublished.</p><?php endif; ?>
<?php if ($episodes === []): ?>
    <p class="empty">No finished episodes yet. Finish a live-feed run from its run inspector to see it here.</p>
<?php endif; ?>
<?php foreach ($episodes as $row):
    $runLink = $url('/admin/runs/' . $row['run_public_id']);
    $status = $row['status'] ?? $row['state'];
    $label = ['published' => 'Published', 'unpublished' => 'Unpublished', 'ready' => 'Ready to publish', 'active' => 'Finishing', 'failed' => 'Finishing failed', 'invalid' => 'Checks failed'][$status] ?? $status;
?>
<section class="setup-card">
    <h2><?= $e($row['title']) ?></h2>
    <p><?= $e($row['local_date']) ?> · <strong class="<?= $status === 'published' ? 'ok-text' : '' ?>"><?= $e($label) ?></strong></p>
    <p class="page-actions">
        <a class="button text-btn" href="<?= $e($runLink . '#finish') ?>">Run inspector</a>
        <?php if ($status === 'published'): ?><a class="button text-btn" href="<?= $e($url('/episodes/' . $row['episode_public_id'])) ?>">Open episode</a><?php endif; ?>
        <?php if ($status === 'ready' || $status === 'unpublished'): ?><a class="button" href="<?= $e($runLink . '/finish/publish') ?>"><?= $status === 'ready' ? 'Publish' : 'Publish again' ?></a><?php endif; ?>
    </p>
    <?php if ($status === 'published'): ?>
    <details>
        <summary>Unpublish</summary>
        <form method="post" class="stack">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="episode" value="<?= $e($row['episode_public_id']) ?>">
            <label>Reason <input name="reason" maxlength="200" required></label>
            <label class="check"><input type="checkbox" name="confirm" value="1" required> <span>Remove this episode from the listener site and the podcast feed</span></label>
            <button type="submit" class="text-btn">Unpublish episode</button>
        </form>
    </details>
    <?php endif; ?>
</section>
<?php endforeach; ?>
