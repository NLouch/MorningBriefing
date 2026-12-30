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
            <label>Written phrase <input class="form-control" name="phrase" maxlength="120" required value="<?= $e($val('phrase')) ?>"><small class="form-text">The word as it appears in the script.</small></label>
            <label>Spoken as <input class="form-control" name="speak_as" maxlength="120" required value="<?= $e($val('speak_as')) ?>"><small class="form-text">Spell it the way it should sound.</small></label>
        </div>
        <div class="page-actions check-row">
            <label class="check"><input class="form-check-input" type="checkbox" name="case_sensitive" value="1" <?= $on('case_sensitive', false) ? 'checked' : '' ?>> <span>Match case</span></label>
            <label class="check"><input class="form-check-input" type="checkbox" name="enabled" value="1" <?= $on('enabled', true) ? 'checked' : '' ?>> <span>Enabled</span></label>
        </div>
        <button class="btn btn-primary" type="submit"><?= empty($r['id']) ? 'Add rule' : 'Save rule' ?></button>
    </form>
<?php }; ?>
<?php $head = ['spell-check', 'Pronunciation', 'Teach the presenters how to say names and tricky words.']; include __DIR__ . '/page-header.php'; ?>
<?php include __DIR__ . '/settings-notice.php'; ?>
<p class="alert alert-info info-note">Rules change how words are spoken. The transcript keeps the written form. Changes apply to the next review audio you confirm.</p>
<section class="card setup-card">
    <h2><i class="fa-solid fa-plus" aria-hidden="true"></i> New rule</h2>
    <?php $form([], $oldId === 0); ?>
</section>
<?php if ($rules === []): ?><p class="empty empty-state">No pronunciation rules yet.</p><?php endif; ?>
<?php foreach ($rules as $r): $isOld = $oldId === (int) $r['id']; ?>
<details class="card setup-card" <?= $isOld ? 'open' : '' ?>>
    <summary><strong><?= $e($r['phrase']) ?></strong> → <?= $e($r['speak_as']) ?><?= (int) $r['enabled'] ? '' : ' · off' ?></summary>
    <?php $form($r, $isOld); ?>
    <form method="post" class="page-actions">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
        <input type="hidden" name="action" value="delete">
        <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Delete this rule</span></label>
        <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
    </form>
</details>
<?php endforeach; ?>
