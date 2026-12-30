<?php
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Http\AdminUi;
$used = $spend['committed'] + $spend['reserved'];
$monthly = $budgets['monthly']['limit'];
?>
<?php $head = ['wallet', 'Costs and budgets', 'See what the programme costs and how close you are to your limits.']; include __DIR__ . '/page-header.php'; ?>
<div class="alert alert-info info-note d-flex flex-wrap gap-2 align-items-center justify-content-between"><span>Paid calls stay blocked until both spending limits and pricing are configured. Unknown price blocks spend.</span> <a class="btn btn-sm btn-primary" href="<?= $e($url('/admin/setup?step=budget')) ?>">Edit limits and pricing</a></div>
<div class="row g-3 stat-row">
<div class="col-md-6 col-xl-3"><div class="card stat-card"><span class="stat-icon tone-info"><?= AdminUi::icon('sterling-sign') ?></span><div><p>This month</p><strong><?= $e(Money::gbpFromMicros($used)) ?></strong><small>of <?= $monthly === null ? 'no limit set' : $e(Money::gbpFromMicros($monthly)) ?></small></div></div></div>
<div class="col-md-6 col-xl-3"><div class="card stat-card"><span class="stat-icon tone-success"><?= AdminUi::icon('receipt') ?></span><div><p>Spent</p><strong><?= $e(Money::gbpFromMicros($spend['committed'])) ?></strong><small>reserved <?= $e(Money::gbpFromMicros($spend['reserved'])) ?></small></div></div></div>
<div class="col-md-6 col-xl-3"><div class="card stat-card"><span class="stat-icon tone-warning"><?= AdminUi::icon('gauge') ?></span><div><p>Per run</p><strong><?= $budgets['run']['limit'] === null ? 'No limit set' : $e(Money::gbpFromMicros($budgets['run']['limit'])) ?></strong><small>limit for one episode</small></div></div></div>
<div class="col-md-6 col-xl-3"><div class="card stat-card"><span class="stat-icon tone-danger"><?= AdminUi::icon('bell') ?></span><div><p>Warning at</p><strong><?= (int) $budgets['monthly']['warning_pct'] ?>%</strong><small>of the monthly limit</small></div></div></div>
</div>
<?php if ($monthly !== null): ?><section class="card setup-card"><div class="card-title-row"><h2>Monthly budget used</h2><strong><?= intdiv($used * 100, max(1, $monthly)) ?>%</strong></div><progress max="100" value="<?= min(100, intdiv($used * 100, $monthly)) ?>" aria-label="Monthly spend"></progress></section><?php endif; ?>
<section class="card setup-card table-card">
<h2><?= AdminUi::icon('tag') ?> Estimated pricing</h2>
<table class="table table-hover align-middle data" data-table>
    <thead><tr><th>Service</th><th>Per call</th><th>Unit price</th><th>Note</th></tr></thead>
    <tbody>
<?php foreach ($overview as $role => $o): if (!\MorningBrief\Domain\Setup\Providers::ROLES[$role]['paid']) { continue; } $p = $o['price']; ?>
    <tr>
        <td class="fw-semibold"><?= $e($o['label']) ?></td>
        <?php if ($p): ?>
        <td class="text-nowrap">about £<?= $e(Money::exactGbp((int) $p['estimate_micros'])) ?></td>
        <td>£<?= $e(Money::exactGbp((int) $p['per_unit_micros'])) ?> per <?= number_format((int) $p['quantity']) ?> <?= $e($p['meter_type']) ?></td>
        <td><?= $e((string) $p['source_note']) ?></td>
        <?php else: ?><td><?= AdminUi::badge('none', 'no price', 'warning') ?></td><td>—</td><td></td><?php endif; ?>
    </tr>
<?php endforeach; ?>
    </tbody>
</table>
</section>
<section class="card setup-card table-card">
<h2><?= AdminUi::icon('book') ?> Ledger</h2>
<?php if ($ledger === []): ?><p class="empty empty-state">No cost entries.</p><?php else: ?>
<table class="table table-hover align-middle data" data-table>
    <thead><tr><th>When</th><th>Entry</th><th>Amount</th><th>Reason</th></tr></thead>
    <tbody>
<?php foreach ($ledger as $entry): ?>
    <tr>
        <td class="text-nowrap" data-order="<?= $e($entry['occurred_at']) ?>"><?= $e(substr((string) $entry['occurred_at'], 0, 16)) ?> UTC</td>
        <td><?= AdminUi::badge((string) $entry['entry_type']) ?></td>
        <td data-order="<?= (int) $entry['gbp_micros'] ?>"><?= $e(Money::gbpFromMicros((int) $entry['gbp_micros'])) ?></td>
        <td class="cell-wide"><?= $e($entry['reason']) ?></td>
    </tr>
<?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
</section>
