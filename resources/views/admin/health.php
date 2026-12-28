<h1>Health</h1>
<ul class="plain">
<?php foreach ($health['checks'] as $name => $check): ?>
    <?php if ($name === 'adapters') continue; ?>
    <li><?= $e((string) $name) ?> · <?= !empty($check['ok']) ? 'pass' : 'attention' ?> · <?= $e((string) ($check['detail'] ?? '')) ?></li>
<?php endforeach; ?>
</ul>
