<?php
$saved0 = ($old['action'] ?? '') === 'save' ? $old : [];
$v = static fn (string $k): string => (string) ($saved0[$k] ?? $programme[$k] ?? '');
$colour = static fn (string $k, string $d): string => preg_match('/^#[0-9a-fA-F]{6}$/', $v($k)) === 1 ? strtolower($v($k)) : $d;
?>
<?php $head = ['palette', 'Branding', 'Set the name, colours and logo listeners see.']; include __DIR__ . '/page-header.php'; ?>
<?php include __DIR__ . '/settings-notice.php'; ?>
<div class="setup-grid setup-grid-wide">
<section class="card setup-card">
    <h2><i class="fa-solid fa-id-card" aria-hidden="true"></i> Programme</h2>
    <p class="card-hint">These details appear on the listener site, cover art and the podcast feed.</p>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="save">
        <label>Programme name <input class="form-control" name="name" maxlength="80" required value="<?= $e($v('name')) ?>"><small class="form-text">Used on covers, in the podcast feed and in the browser tab.</small></label>
        <label>Description <textarea class="form-control" name="description" maxlength="500" rows="3" required><?= $e($v('description')) ?></textarea><small class="form-text">A sentence or two describing the programme.</small></label>
        <label>Wordmark <input class="form-control" name="wordmark" maxlength="40" required value="<?= $e($v('wordmark')) ?>"><small class="form-text">Short text used when there is no logo.</small></label>
        <div class="field-row">
            <label>Presenter A <input class="form-control" name="host_a" maxlength="40" required value="<?= $e($v('host_a')) ?>"><small class="form-text">Name of the first presenter.</small></label>
            <label>Presenter B <input class="form-control" name="host_b" maxlength="40" required value="<?= $e($v('host_b')) ?>"><small class="form-text">Name of the second presenter.</small></label>
        </div>
        <div class="field-row">
            <label>Accent colour <input class="form-control form-control-color" type="color" name="accent" value="<?= $e($colour('accent', '#1cb9a5')) ?>"><small class="form-text">Buttons and highlights.</small></label>
            <label>Background colour <input class="form-control form-control-color" type="color" name="canvas" value="<?= $e($colour('canvas', '#101922')) ?>"><small class="form-text">The dark background of the listener site.</small></label>
        </div>
        <p class="muted-admin">Use a dark background so listener text stays readable.</p>
        <button class="btn btn-primary" type="submit">Save branding</button>
    </form>
</section>
<div class="stack-col">
<section class="card setup-card">
    <h2><i class="fa-solid fa-image" aria-hidden="true"></i> Logo</h2>
    <?php if ($logo !== null): ?>
        <div class="logo-preview"><img src="<?= $e($url('/brand/logo?v=' . (int) $logo['id'])) ?>" alt="Current logo"></div>
    <?php else: ?>
        <p>No logo uploaded. The wordmark <strong><?= $e($programme['wordmark'] ?? '') ?></strong> is used instead.</p>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="upload">
        <label>Logo image <input class="form-control" type="file" name="logo" accept="image/png,image/jpeg,image/webp" required></label>
        <p class="muted-admin">PNG, JPEG or WebP up to 2 MB. A transparent PNG works best on cover art.</p>
        <button class="btn btn-primary" type="submit"><?= $logo !== null ? 'Replace logo' : 'Upload logo' ?></button>
    </form>
    <?php if ($logo !== null): ?>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="remove">
        <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Remove this logo</span></label>
        <button type="submit" class="btn btn-outline-danger">Remove logo</button>
    </form>
    <?php endif; ?>
</section>
<section class="card setup-card">
    <h2><i class="fa-solid fa-eye" aria-hidden="true"></i> Cover preview</h2>
    <img class="cover-preview" src="<?= $e($url('/admin/branding/preview?v=' . \MorningBrief\Application\SettingsController::themeVersion((array) $programme))) ?>" width="600" height="600" alt="Preview of the cover art layout" loading="lazy">
    <?php if (!$gd): ?><p class="muted-admin">This server has no GD image library, so covers use the plain fallback and cannot show the logo.</p><?php endif; ?>
</section>
</div>
</div>
