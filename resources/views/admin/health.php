<?php
use MorningBrief\Http\AdminUi;
$checks = array_diff_key($health['checks'], ['adapters' => 1]);
$passing = count(array_filter($checks, static fn (array $c): bool => !empty($c['ok'])));
$ready = count(array_filter($overview, static fn (array $o): bool => $o['missing'] === []));
?>
<?php $head = ['heart-pulse', 'Health', 'Check that the server, cron job and providers are working.']; include __DIR__ . '/page-header.php'; ?>
<div class="row g-3 stat-row">
    <div class="col-sm-4"><div class="card stat-card"><span class="stat-icon tone-success"><?= AdminUi::icon('circle-check') ?></span><div><p>Checks passing</p><strong><?= $passing ?> / <?= count($checks) ?></strong></div></div></div>
    <div class="col-sm-4"><div class="card stat-card"><span class="stat-icon tone-info"><?= AdminUi::icon('plug') ?></span><div><p>Providers configured</p><strong><?= $ready ?> / <?= count($overview) ?></strong></div></div></div>
    <div class="col-sm-4"><div class="card stat-card"><span class="stat-icon tone-<?= $store_problem === null ? 'success' : 'danger' ?>"><?= AdminUi::icon('key') ?></span><div><p>Credential storage</p><strong><?= $store_problem === null ? 'Ready' : 'Attention' ?></strong></div></div></div>
</div>
<div class="row g-4">
<div class="col-xl-6">
<section class="card setup-card h-100">
<h2><?= AdminUi::icon('server') ?> Server</h2>
<ul class="check-list">
<?php foreach ($checks as $name => $check): $ok = !empty($check['ok']); ?>
    <li class="<?= $ok ? 'is-pass' : 'is-fail' ?>">
        <?= AdminUi::icon($ok ? 'circle-check' : 'triangle-exclamation') ?>
        <div><strong><?= $e(AdminUi::label((string) $name)) ?></strong><span><?= $e((string) ($check['detail'] ?? '')) ?></span></div>
        <?= AdminUi::badge($ok ? 'pass' : 'attention') ?>
    </li>
<?php endforeach; ?>
</ul>
</section>
</div>
<div class="col-xl-6">
<section class="card setup-card h-100">
<div class="card-title-row"><h2><?= AdminUi::icon('plug') ?> Provider setup</h2><a class="btn btn-sm btn-outline-secondary" href="<?= $e($url('/admin/setup')) ?>">Open provider setup</a></div>
<ul class="check-list">
    <li class="<?= $store_problem === null ? 'is-pass' : 'is-fail' ?>"><?= AdminUi::icon($store_problem === null ? 'circle-check' : 'triangle-exclamation') ?><div><strong>Credential storage</strong><span><?= $store_problem === null ? 'encryption key available' : $e($store_problem) ?></span></div><?= AdminUi::badge($store_problem === null ? 'pass' : 'attention') ?></li>
<?php foreach ($overview as $o): $ok = $o['missing'] === []; ?>
    <li class="<?= $ok ? 'is-pass' : 'is-idle' ?>"><?= AdminUi::icon($ok ? 'circle-check' : 'circle-minus') ?><div><strong><?= $e($o['label']) ?></strong><?php if ($o['check'] !== []): ?><span><?= $e((string) ($o['check']['message'] ?? '')) ?></span><?php endif; ?></div><?= AdminUi::badge($ok ? 'configured' : 'idle', $ok ? 'configured' : 'not set up') ?></li>
<?php endforeach; ?>
</ul>
</section>
</div>
</div>
