<h1>Health</h1>
<ul class="plain">
<?php foreach ($health['checks'] as $name => $check): ?>
    <?php if ($name === 'adapters') continue; ?>
    <li><?= $e((string) $name) ?> · <?= !empty($check['ok']) ? 'pass' : 'attention' ?> · <?= $e((string) ($check['detail'] ?? '')) ?></li>
<?php endforeach; ?>
</ul>
<h2>Provider setup</h2>
<ul class="plain">
    <li>Credential storage · <?= $store_problem === null ? 'pass · encryption key configured' : 'attention · ' . $e($store_problem) ?></li>
<?php foreach ($overview as $o): ?>
    <li><?= $e($o['label']) ?> · <?= $o['missing'] === [] ? 'configured' : 'not set up' ?><?= $o['check'] !== [] ? ' · ' . $e((string) ($o['check']['message'] ?? '')) : '' ?></li>
<?php endforeach; ?>
</ul>
<p><a href="<?= $e($url('/admin/setup')) ?>">Open provider setup</a></p>
