<h1>Audit</h1>
<ul class="plain">
<?php foreach ($events as $event): ?>
    <li><?= $e($event['created_at']) ?> · <?= $e($event['event']) ?></li>
<?php endforeach; ?>
</ul>
