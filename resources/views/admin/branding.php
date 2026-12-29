<?php
$saved0 = ($old['action'] ?? '') === 'save' ? $old : [];
$v = static fn (string $k): string => (string) ($saved0[$k] ?? $programme[$k] ?? '');
$colour = static fn (string $k, string $d): string => preg_match('/^#[0-9a-fA-F]{6}$/', $v($k)) === 1 ? strtolower($v($k)) : $d;
?>
<h1>Branding</h1>
<?php include __DIR__ . '/settings-notice.php'; ?>
<div class="setup-grid">
<section class="setup-card">
    <h2>Programme</h2>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="save">
        <label>Programme name <input name="name" maxlength="80" required value="<?= $e($v('name')) ?>"></label>
        <label>Description <textarea name="description" maxlength="500" rows="3" required><?= $e($v('description')) ?></textarea></label>
        <label>Wordmark <input name="wordmark" maxlength="40" required value="<?= $e($v('wordmark')) ?>"></label>
        <div class="field-row">
            <label>Presenter A <input name="host_a" maxlength="40" required value="<?= $e($v('host_a')) ?>"></label>
            <label>Presenter B <input name="host_b" maxlength="40" required value="<?= $e($v('host_b')) ?>"></label>
        </div>
        <div class="field-row">
            <label>Accent colour <input type="color" name="accent" value="<?= $e($colour('accent', '#1cb9a5')) ?>"></label>
            <label>Background colour <input type="color" name="canvas" value="<?= $e($colour('canvas', '#101922')) ?>"></label>
        </div>
        <p class="muted-admin">Use a dark background so listener text stays readable.</p>
        <button type="submit">Save branding</button>
    </form>
</section>
<div class="stack-col">
<section class="setup-card">
    <h2>Logo</h2>
    <?php if ($logo !== null): ?>
        <div class="logo-preview"><img src="<?= $e($url('/brand/logo?v=' . (int) $logo['id'])) ?>" alt="Current logo"></div>
    <?php else: ?>
        <p>No logo uploaded. The wordmark <strong><?= $e($programme['wordmark'] ?? '') ?></strong> is used instead.</p>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="upload">
        <label>Logo image <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required></label>
        <p class="muted-admin">PNG, JPEG or WebP up to 2 MB. A transparent PNG works best on cover art.</p>
        <button type="submit"><?= $logo !== null ? 'Replace logo' : 'Upload logo' ?></button>
    </form>
    <?php if ($logo !== null): ?>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="remove">
        <label class="check"><input type="checkbox" name="confirm" value="1" required> <span>Remove this logo</span></label>
        <button type="submit" class="text-btn">Remove logo</button>
    </form>
    <?php endif; ?>
</section>
<section class="setup-card">
    <h2>Cover preview</h2>
    <img class="cover-preview" src="<?= $e($url('/admin/branding/preview?v=' . \MorningBrief\Application\SettingsController::themeVersion((array) $programme))) ?>" width="600" height="600" alt="Preview of the cover art layout" loading="lazy">
    <?php if (!$gd): ?><p class="muted-admin">This server has no GD image library, so covers use the plain fallback and cannot show the logo.</p><?php endif; ?>
</section>
</div>
</div>
