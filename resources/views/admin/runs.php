<h1>Runs</h1>
<?php if ($runs === []): ?>
    <p class="empty">No runs yet.</p>
<?php else: ?>
<table class="data">
    <thead><tr><th>Date</th><th>State</th><th>Stage</th><th>Mode</th></tr></thead>
    <tbody>
    <?php foreach ($runs as $run): ?>
        <tr>
            <td><a href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>"><?= $e($run['local_date']) ?></a></td>
            <td><?= $e($run['state']) ?></td>
            <td><?= $e($run['current_stage'] ?? '') ?></td>
            <td><?= $e($run['mode']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
