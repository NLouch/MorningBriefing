<?php use MorningBrief\Http\AdminUi; ?>
<?php $head = ['ban', 'Exclusions', 'Keep unwanted stories out of every episode.']; include __DIR__ . '/page-header.php'; ?>
<p class="alert alert-info info-note">Hard exclusions always win, including default spoiler blocks.</p>
<div class="row g-4">
<div class="col-lg-4">
<section class="card setup-card">
<h2><?= AdminUi::icon('plus') ?> New exclusion</h2>
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label>Phrase <input class="form-control" name="pattern" maxlength="255" required><small class="form-text">Stories containing this word or phrase are left out.</small></label>
    <button class="btn btn-primary" type="submit">Add exclusion</button>
</form>
</section>
</div>
<div class="col-lg-8 item-list">
<?php if ($rules === []): ?><p class="empty empty-state">No exclusions yet.</p><?php endif; ?>
<?php foreach ($rules as $rule): ?>
<details class="card setup-card">
    <summary><strong><?= $e($rule['pattern']) ?></strong> <span class="muted-admin small"><?= $e($rule['reason']) ?></span> <span class="summary-badges"><?= AdminUi::badge((int) $rule['enabled'] ? 'on' : 'off') ?></span></summary>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $rule['id'] ?>">
        <input type="hidden" name="action" value="update">
        <div class="field-row">
        <label>Phrase <input class="form-control" name="pattern" maxlength="255" required value="<?= $e($rule['pattern']) ?>"><small class="form-text">The text to block.</small></label>
        <label>Reason <input class="form-control" name="reason" maxlength="255" value="<?= $e($rule['reason']) ?>"><small class="form-text">A reminder of why it is blocked.</small></label>
        </div>
        <button class="btn btn-primary" type="submit">Save exclusion</button>
    </form>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $rule['id'] ?>">
        <button type="submit" name="action" value="toggle" class="btn btn-sm btn-outline-secondary text-btn"><?= (int) $rule['enabled'] ? 'Turn off' : 'Turn on' ?></button>
    </form>
</details>
<?php endforeach; ?>
</div>
</div>
