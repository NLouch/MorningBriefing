<h1>Run inspector</h1>
<p><?= $e($run['public_id']) ?> · <?= $e($run['state']) ?></p>
<?php if (!empty($run['error_summary'])): ?><p class="error"><?= $e($run['error_summary']) ?></p><?php endif; ?>
<ol class="timeline">
<?php foreach ($stages as $stage): ?>
    <li>
        <strong><?= $e($stage['stage_key']) ?></strong>
        <span><?= $e($stage['state']) ?></span>
        <?php if (!empty($stage['error_summary'])): ?><em><?= $e($stage['error_summary']) ?></em><?php endif; ?>
    </li>
<?php endforeach; ?>
</ol>
