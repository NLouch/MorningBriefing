<?php use MorningBrief\Http\AdminUi; ?>
<?php $head = ['list-check', 'Audit', 'A record of the changes and actions taken in the newsroom.']; include __DIR__ . '/page-header.php'; ?>
<section class="card setup-card table-card">
<?php if ($events === []): ?><p class="empty empty-state">No audit events yet.</p><?php else: ?>
<table class="table table-hover align-middle data" data-table>
    <thead><tr><th>When</th><th>Event</th><th>Area</th><th>Reference</th></tr></thead>
    <tbody>
    <?php foreach ($events as $event): ?>
        <tr>
            <td class="text-nowrap" data-order="<?= $e($event['created_at']) ?>"><?= $e(AdminUi::when($event['created_at'])) ?></td>
            <td><code><?= $e($event['event']) ?></code></td>
            <td><?= AdminUi::badge((string) $event['entity_type'], null, 'secondary') ?></td>
            <td class="small text-break"><?= $e((string) ($event['entity_id'] ?? '')) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
</section>
