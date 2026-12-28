<h1>Exclusions</h1>
<p>Hard exclusions always win, including default spoiler blocks.</p>
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label>Phrase <input name="pattern" required></label>
    <button type="submit">Add exclusion</button>
</form>
<ul class="plain">
<?php foreach ($rules as $rule): ?>
    <li><?= $e($rule['pattern']) ?> · <?= $e($rule['reason']) ?></li>
<?php endforeach; ?>
</ul>
