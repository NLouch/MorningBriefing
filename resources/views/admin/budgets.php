<h1>Costs and budgets</h1>
<p>Paid calls stay blocked until a monthly limit and pricing are configured. Unknown price blocks spend.</p>
<ul class="plain">
<?php foreach ($budgets as $budget): ?>
    <li><?= $e($budget['scope']) ?> · limit <?= $budget['limit_micros'] === null ? 'unset' : $e((string) $budget['limit_micros']) ?> · warning <?= (int) $budget['warning_pct'] ?>%</li>
<?php endforeach; ?>
</ul>
<h2>Ledger</h2>
<?php if ($ledger === []): ?><p class="empty">No cost entries.</p><?php endif; ?>
