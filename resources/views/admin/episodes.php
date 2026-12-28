<h1>Episodes</h1>
<?php if ($episodes === []): ?>
    <p class="empty">No draft or published episodes. A faux finished edition is not created.</p>
<?php else: ?>
    <ul class="plain">
        <?php foreach ($episodes as $episode): ?>
            <li><?= $e($episode['title']) ?> · <?= $e($episode['status']) ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
