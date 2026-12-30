<?php use MorningBrief\Http\AdminUi; ?>
<?php $head = ['comment-dots', 'Feedback', 'What listeners said about individual stories on the episode page.']; include __DIR__ . '/page-header.php'; ?>
<section class="card setup-card table-card">
<?php if ($rows === []): ?><p class="empty empty-state">No feedback yet.</p><?php else: ?>
<table class="table table-hover align-middle data" data-table>
    <thead><tr><th>When</th><th>Kind</th><th>Response</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
        <tr>
            <td class="text-nowrap" data-order="<?= $e($row['created_at']) ?>"><?= $e(AdminUi::when($row['created_at'])) ?></td>
            <td><?= $e(AdminUi::label((string) $row['dimension'])) ?></td>
            <td><?= $e(AdminUi::label((string) $row['value'])) ?></td>
            <td><?= (int) $row['active'] ? AdminUi::badge('active', 'Active', 'success') : AdminUi::badge('removed', 'Removed', 'secondary') ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
</section>
