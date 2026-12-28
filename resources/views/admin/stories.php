<h1>Story memory</h1>
<?php if ($stories === []): ?>
    <p class="empty">No stories stored yet.</p>
<?php else: ?>
    <ul class="plain">
        <?php foreach ($stories as $story): ?>
            <li><?= $e($story['canonical_title']) ?> · <?= $e($story['lifecycle_status']) ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
