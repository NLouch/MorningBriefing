<h1>Voices</h1>
<p>Choose the two presenter voices in <a href="<?= $e($url('/admin/setup?step=voices')) ?>">Provider setup</a>. No paid preview is made from this screen yet.</p>
<div class="setup-grid">
<?php foreach ($voices as $slot => $v): ?>
    <section class="setup-card">
        <h2>Presenter <?= $e($slot) ?></h2>
        <?php if ($v === null): ?>
            <p class="empty">No voice assigned.</p>
        <?php else: ?>
            <p><?= $e($v['name']) ?> · <?= $e((string) $v['accent']) ?></p>
            <p>Voice ID <code><?= $e($v['external_voice_id']) ?></code></p>
            <p class="muted-admin">Model <?= $e((string) ($v['model'] ?: 'not set')) ?> · check <?= $e($v['validation_status']) ?></p>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>
