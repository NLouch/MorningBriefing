<?php use MorningBrief\Domain\Budget\Money; ?>
<h1>Costs and budgets</h1>
<p>Paid calls stay blocked until both spending limits and pricing are configured. Unknown price blocks spend. <a href="<?= $e($url('/admin/setup?step=budget')) ?>">Edit limits and pricing</a></p>
<?php $used = $spend['committed'] + $spend['reserved']; $monthly = $budgets['monthly']['limit']; ?>
<div class="setup-grid">
<section class="setup-card">
    <h2>This month</h2>
    <p><?= $e(Money::gbpFromMicros($used)) ?> of <?= $monthly === null ? 'no limit set' : $e(Money::gbpFromMicros($monthly)) ?></p>
    <?php if ($monthly !== null): ?><progress max="100" value="<?= min(100, intdiv($used * 100, $monthly)) ?>" aria-label="Monthly spend"></progress><?php endif; ?>
    <p class="muted-admin">Spent <?= $e(Money::gbpFromMicros($spend['committed'])) ?> · reserved <?= $e(Money::gbpFromMicros($spend['reserved'])) ?> · warning at <?= (int) $budgets['monthly']['warning_pct'] ?>%</p>
</section>
<section class="setup-card">
    <h2>Per run</h2>
    <p><?= $budgets['run']['limit'] === null ? 'No limit set' : 'Limit ' . $e(Money::gbpFromMicros($budgets['run']['limit'])) ?></p>
</section>
</div>
<h2>Estimated pricing</h2>
<ul class="plain">
<?php foreach ($overview as $role => $o): if (!\MorningBrief\Domain\Setup\Providers::ROLES[$role]['paid']) { continue; } $p = $o['price']; ?>
    <li><?= $e($o['label']) ?>: <?php if ($p): ?>about £<?= $e(Money::exactGbp((int) $p['estimate_micros'])) ?> per call · £<?= $e(Money::exactGbp((int) $p['per_unit_micros'])) ?> per <?= number_format((int) $p['quantity']) ?> <?= $e($p['meter_type']) ?> · <?= $e((string) $p['source_note']) ?><?php else: ?>no price<?php endif; ?></li>
<?php endforeach; ?>
</ul>
<h2>Ledger</h2>
<?php if ($ledger === []): ?><p class="empty">No cost entries.</p><?php else: ?>
<ul class="plain">
<?php foreach ($ledger as $entry): ?>
    <li><?= $e(substr((string) $entry['occurred_at'], 0, 16)) ?> UTC · <?= $e($entry['entry_type']) ?> · <?= $e(Money::gbpFromMicros((int) $entry['gbp_micros'])) ?> · <?= $e($entry['reason']) ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
