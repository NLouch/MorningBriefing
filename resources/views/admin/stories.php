<h1>Story memory</h1>
<p>Last reported stays empty until a successful publication. Seeing a story in a run does not mark it as covered. New candidates are compared with stories published in the last 14 days. Unchanged stories are skipped and real developments are covered as updates.</p>
<?php if ($stories === []): ?>
    <p class="empty">No stories stored yet.</p>
<?php else: ?>
    <table class="data">
        <thead><tr><th>Story</th><th>Status</th><th>Last seen</th><th>Last reported</th></tr></thead>
        <tbody>
        <?php foreach ($stories as $story): ?>
            <tr>
                <td><?= $e($story['canonical_title']) ?></td>
                <td><?= $e($story['lifecycle_status']) ?></td>
                <td><?= $e($story['last_seen_at']) ?></td>
                <td><?= $e($story['last_reported_at'] ?? 'Not reported') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
