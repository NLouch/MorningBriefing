<?php
use MorningBrief\Application\NotificationService;
use MorningBrief\Application\ScheduleService;
use MorningBrief\Infrastructure\Adapters\SmtpMailer;
?>
<h1>Notifications</h1>
<?php include __DIR__ . '/settings-notice.php'; ?>
<?php if ($test !== null): ?><p class="<?= $test['ok'] ? 'ok-text' : 'error' ?>" role="status"><?= $e($test['message']) ?></p><?php endif; ?>
<p>Emails about automatic runs go out through your SMTP settings. A failed email never affects publication.</p>
<div class="setup-grid">
<section class="setup-card">
    <h2>SMTP</h2>
    <?php if ($missing !== []): ?>
        <p class="bad-text">Still needed: <?= $e(implode(', ', $missing)) ?>.</p>
    <?php else: ?>
        <p class="ok-text">Sending through <?= $e($smtp['host']) ?>:<?= $e($smtp['port']) ?> to <?= $e($smtp['to']) ?>.</p>
    <?php endif; ?>
    <p><a href="<?= $e($url('/admin/setup?step=models')) ?>">SMTP settings</a> · <a href="<?= $e($url('/admin/setup?step=credentials')) ?>">SMTP password</a></p>
    <form method="post" data-once="Sending…">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="test">
        <button type="submit">Send test email</button>
    </form>
</section>
<section class="setup-card">
    <h2>Send an email when</h2>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="save">
        <?php foreach (NotificationService::KINDS as $k => $label): ?>
            <label class="check"><input type="checkbox" name="<?= $k ?>" value="1" <?= $kinds[$k] ? 'checked' : '' ?>> <span><?= $e($label) ?></span></label>
        <?php endforeach; ?>
        <button type="submit">Save notifications</button>
    </form>
</section>
</div>
<h2>Recent emails</h2>
<?php if ($events === []): ?>
    <p class="empty">No emails yet.</p>
<?php else: ?>
<table class="data">
    <thead><tr><th>When</th><th>Subject</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($events as $n): ?>
        <tr>
            <td><?= $e(ScheduleService::local((string) $n['created_at'])) ?></td>
            <td><?php if ($n['run_public_id']): ?><a href="<?= $e($url('/admin/runs/' . $n['run_public_id'])) ?>"><?= $e((string) $n['subject']) ?></a><?php else: ?><?= $e((string) $n['subject']) ?><?php endif; ?></td>
            <td><?= $e($n['status']) ?><?= $n['error_code'] ? ' · ' . $e(SmtpMailer::describe((string) $n['error_code'])) : '' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
