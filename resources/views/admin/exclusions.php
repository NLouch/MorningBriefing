<h1>Exclusions</h1>
<p>Hard exclusions always win, including default spoiler blocks.</p>
<section class="setup-card">
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label>Phrase <input name="pattern" maxlength="255" required></label>
    <button type="submit">Add exclusion</button>
</form>
</section>
<?php foreach ($rules as $rule): ?>
<details class="setup-card">
    <summary><strong><?= $e($rule['pattern']) ?></strong> · <?= $e($rule['reason']) ?><?= (int) $rule['enabled'] ? '' : ' · off' ?></summary>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $rule['id'] ?>">
        <input type="hidden" name="action" value="update">
        <label>Phrase <input name="pattern" maxlength="255" required value="<?= $e($rule['pattern']) ?>"></label>
        <label>Reason <input name="reason" maxlength="255" value="<?= $e($rule['reason']) ?>"></label>
        <button type="submit">Save exclusion</button>
    </form>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $rule['id'] ?>">
        <button type="submit" name="action" value="toggle" class="text-btn"><?= (int) $rule['enabled'] ? 'Turn off' : 'Turn on' ?></button>
    </form>
</details>
<?php endforeach; ?>
