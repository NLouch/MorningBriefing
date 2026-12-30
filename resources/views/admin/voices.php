<?php use MorningBrief\Http\AdminUi; ?>
<?php $head = ['headphones', 'Voices', 'The two presenter voices that read your programme.']; include __DIR__ . '/page-header.php'; ?>
<div class="alert alert-info info-note d-flex flex-wrap gap-2 align-items-center justify-content-between"><span>Choose the two presenter voices in Provider setup. You can hear a short sample of both voices from a finished live draft.</span> <a class="btn btn-sm btn-primary" href="<?= $e($url('/admin/setup?step=voices')) ?>">Edit voices</a></div>
<div class="setup-grid setup-grid-wide">
<?php foreach ($voices as $slot => $v): ?>
    <section class="card setup-card voice-card">
        <div class="voice-head"><span class="voice-avatar"><?= $e($slot) ?></span><h2>Presenter <?= $e($slot) ?></h2></div>
        <?php if ($v === null): ?>
            <p class="empty empty-state">No voice assigned.</p>
        <?php else: ?>
            <p class="voice-name"><?= $e($v['name']) ?> <span class="muted-admin"><?= $e((string) $v['accent']) ?></span></p>
            <dl class="defs">
                <dt>Voice ID</dt><dd><code><?= $e($v['external_voice_id']) ?></code></dd>
                <dt>Model</dt><dd><?= $e((string) ($v['model'] ?: 'not set')) ?></dd>
                <dt>Check</dt><dd><?= AdminUi::badge((string) $v['validation_status']) ?></dd>
            </dl>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>
