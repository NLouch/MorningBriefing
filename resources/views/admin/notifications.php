<?php
use MorningBrief\Application\NotificationService;
use MorningBrief\Application\ScheduleService;
use MorningBrief\Infrastructure\Adapters\SmtpMailer;
?>
<?php $head = ['bell', 'Notifications', 'Get an email when an automatic run needs your attention.']; include __DIR__ . '/page-header.php'; ?>
<?php include __DIR__ . '/settings-notice.php'; ?>
<?php if ($test !== null): ?><p class="alert <?= $test['ok'] ? 'alert-success ok-text' : 'alert-danger error' ?>" role="status"><?= $e($test['message']) ?></p><?php endif; ?>
<p class="alert alert-info info-note">Emails about automatic runs go out through your SMTP settings. A failed email never affects publication.</p>
<div class="setup-grid setup-grid-wide">
<section class="card setup-card">
    <h2><i class="fa-solid fa-envelope" aria-hidden="true"></i> SMTP</h2>
    <?php if ($missing !== []): ?>
        <p class="alert alert-danger bad-text">Still needed: <?= $e(implode(', ', $missing)) ?>.</p>
    <?php else: ?>
        <p class="alert alert-success ok-text">Sending through <?= $e($smtp['host']) ?>:<?= $e($smtp['port']) ?> to <?= $e($smtp['to']) ?>.</p>
    <?php endif; ?>
    <p class="page-actions"><a class="btn btn-sm btn-outline-secondary" href="<?= $e($url('/admin/setup?step=models')) ?>">SMTP settings</a> <a class="btn btn-sm btn-outline-secondary" href="<?= $e($url('/admin/setup?step=credentials')) ?>">SMTP password</a></p>
    <form method="post" data-once="Sending…">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="test">
        <button class="btn btn-primary" type="submit">Send test email</button>
    </form>
</section>
<section class="card setup-card">
    <h2><i class="fa-solid fa-bell" aria-hidden="true"></i> Send an email when</h2>
    <p class="card-hint">Tick the events you want to hear about.</p>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="save">
        <?php foreach (NotificationService::KINDS as $k => $label): ?>
            <label class="check check-card"><input class="form-check-input" type="checkbox" name="<?= $k ?>" value="1" <?= $kinds[$k] ? 'checked' : '' ?>> <span><?= $e($label) ?></span></label>
        <?php endforeach; ?>
        <button class="btn btn-primary" type="submit">Save notifications</button>
    </form>
</section>
</div>
<section class="card setup-card table-card">
<h2><i class="fa-solid fa-inbox" aria-hidden="true"></i> Recent emails</h2>
<?php if ($events === []): ?>
    <p class="empty empty-state">No emails yet.</p>
<?php else: ?>
<table class="table table-hover align-middle data" data-table>
    <thead><tr><th>When</th><th>Subject</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($events as $n): ?>
        <tr>
            <td class="text-nowrap" data-order="<?= $e((string) $n['created_at']) ?>"><?= $e(ScheduleService::local((string) $n['created_at'])) ?></td>
            <td><?php if ($n['run_public_id']): ?><a href="<?= $e($url('/admin/runs/' . $n['run_public_id'])) ?>"><?= $e((string) $n['subject']) ?></a><?php else: ?><?= $e((string) $n['subject']) ?><?php endif; ?></td>
            <td><?= \MorningBrief\Http\AdminUi::badge((string) $n['status']) ?><?= $n['error_code'] ? ' · ' . $e(SmtpMailer::describe((string) $n['error_code'])) : '' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
</section>
