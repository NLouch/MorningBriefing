<h1>Story history</h1>
<?php if ($stories === []): ?>
    <p class="empty">Published story history will appear after the first edition.</p>
<?php else: ?>
    <ul class="card-list">
        <?php foreach ($stories as $story): ?>
            <li>
                <strong><?= $e($story['canonical_title']) ?></strong>
                <span><?= $e($story['lifecycle_status']) ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
