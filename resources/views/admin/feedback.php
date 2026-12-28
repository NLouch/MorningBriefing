<h1>Feedback</h1>
<?php if ($rows === []): ?><p class="empty">No feedback yet.</p><?php endif; ?>
<ul class="plain">
<?php foreach ($rows as $row): ?>
    <li><?= $e($row['dimension']) ?> · <?= $e($row['value']) ?></li>
<?php endforeach; ?>
</ul>
