<h1>Backups</h1>
<p>A local encrypted backup can be created here. Off-host disaster recovery is deferred and is not claimed.</p>
<?php if (!empty($error)): ?><p class="error"><?= $e($error) ?></p><?php endif; ?>
<?php if (!empty($created)): ?><p class="notice">Backup written. <?= $e($created['note'] ?? '') ?></p><?php endif; ?>
<form method="post">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <button type="submit">Create local backup</button>
</form>
<ul class="plain">
<?php foreach ($backups as $backup): ?>
    <li><?= $e($backup['created_at']) ?> · <?= $e($backup['status']) ?></li>
<?php endforeach; ?>
</ul>
