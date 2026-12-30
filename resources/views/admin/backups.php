<?php use MorningBrief\Http\AdminUi; ?>
<?php $head = ['box-archive', 'Backups', 'Create and review encrypted copies of the newsroom data.']; include __DIR__ . '/page-header.php'; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if (!empty($created)): ?><p class="alert alert-success notice" role="status">Backup written. <?= $e($created['note'] ?? '') ?></p><?php endif; ?>
<section class="card setup-card action-card">
    <div>
        <h2><?= AdminUi::icon('shield-halved') ?> Local backup</h2>
        <p class="muted-admin mb-0">Creates an encrypted copy of the newsroom data on this Hostinger account. Backups stay here; there is no separate off-host copy.</p>
    </div>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button class="btn btn-primary" type="submit"><?= AdminUi::icon('download') ?> Create local backup</button>
    </form>
</section>
<section class="card setup-card table-card">
<h2>Backup history</h2>
<?php if ($backups === []): ?><p class="empty empty-state">No backups yet.</p><?php else: ?>
<table class="table table-hover align-middle data" data-table>
    <thead><tr><th>Created</th><th>Type</th><th>Size</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($backups as $backup): ?>
        <tr>
            <td class="text-nowrap" data-order="<?= $e($backup['created_at']) ?>"><?= $e(AdminUi::when($backup['created_at'])) ?></td>
            <td><?= $e(AdminUi::label((string) $backup['type'])) ?></td>
            <td data-order="<?= (int) $backup['size'] ?>"><?= $e(number_format((int) $backup['size'] / 1024, 1)) ?> KB</td>
            <td><?= AdminUi::badge((string) $backup['status']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
</section>
