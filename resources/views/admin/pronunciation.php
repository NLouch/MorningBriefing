<?php
$oldId = isset($old['phrase']) ? (int) ($old['id'] ?? 0) : -1;
$form = static function (array $r, bool $isOld) use ($e, $csrf, $old): void {
    $val = static fn (string $k): string => (string) ($isOld ? ($old[$k] ?? '') : ($r[$k] ?? ''));
    $on = static fn (string $k, bool $d): bool => $isOld ? ($old[$k] ?? '') === '1' : (isset($r[$k]) ? (bool) $r[$k] : $d);
    ?>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <?php if (!empty($r['id'])): ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><?php endif; ?>
        <div class="field-row">
            <label>Written phrase <input name="phrase" maxlength="120" required value="<?= $e($val('phrase')) ?>"></label>
            <label>Spoken as <input name="speak_as" maxlength="120" required value="<?= $e($val('speak_as')) ?>"></label>
        </div>
        <div class="page-actions">
            <label class="check"><input type="checkbox" name="case_sensitive" value="1" <?= $on('case_sensitive', false) ? 'checked' : '' ?>> <span>Match case</span></label>
            <label class="check"><input type="checkbox" name="enabled" value="1" <?= $on('enabled', true) ? 'checked' : '' ?>> <span>Enabled</span></label>
        </div>
        <button type="submit"><?= empty($r['id']) ? 'Add rule' : 'Save rule' ?></button>
    </form>
<?php }; ?>
<h1>Pronunciation</h1>
<?php include __DIR__ . '/settings-notice.php'; ?>
<p>Rules change how words are spoken. The transcript keeps the written form. Changes apply to the next review audio you confirm.</p>
<section class="setup-card">
    <h2>New rule</h2>
    <?php $form([], $oldId === 0); ?>
</section>
<?php if ($rules === []): ?><p class="empty">No pronunciation rules yet.</p><?php endif; ?>
<?php foreach ($rules as $r): $isOld = $oldId === (int) $r['id']; ?>
<details class="setup-card" <?= $isOld ? 'open' : '' ?>>
    <summary><strong><?= $e($r['phrase']) ?></strong> → <?= $e($r['speak_as']) ?><?= (int) $r['enabled'] ? '' : ' · off' ?></summary>
    <?php $form($r, $isOld); ?>
    <form method="post" class="page-actions">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
        <input type="hidden" name="action" value="delete">
        <label class="check"><input type="checkbox" name="confirm" value="1" required> <span>Delete this rule</span></label>
        <button type="submit" class="text-btn">Delete</button>
    </form>
</details>
<?php endforeach; ?>
