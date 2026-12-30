<?php
use MorningBrief\Application\ScheduleService;
use MorningBrief\Domain\Budget\Money;
$m = static fn (?int $v): string => $v === null ? 'not set' : Money::gbpFromMicros($v);
?>
<?php $head = ['robot', 'Turn on automatic runs', 'Confirm the spending limits before episodes are produced on their own.']; include __DIR__ . '/page-header.php'; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<div class="confirm-layout">
<section class="card live-feeds confirm-summary" aria-label="Budget limits">
    <h2><i class="fa-solid fa-wallet" aria-hidden="true"></i> Budget limits</h2>
    <p class="live-draft-total">Up to <?= $e($m($ready['limits']['run'])) ?> per run</p>
    <p>Up to <?= $e($m($ready['limits']['monthly'])) ?> per month. <?= $e($m($ready['spent'])) ?> has been spent or reserved this month.</p>
    <p class="muted-admin">Every paid call is checked against both limits before it is made. A run that would go over either limit stops. <a href="<?= $e($url('/admin/setup?step=budget')) ?>">Change limits</a></p>
</section>
<section class="card setup-card">
    <h2><i class="fa-solid fa-list-check" aria-hidden="true"></i> What happens</h2>
    <p>Each scheduled run collects your live feeds, selects stories and then pays for OpenAI research and scripting, ElevenLabs audio, CloudConvert mastering<?= $automation['art'] === 'generate' ? ' and OpenAI cover art' : '' ?>, without a browser open.</p>
    <p><?= $automation['publish'] === 'auto' ? 'Episodes that pass their checks are published automatically.' : 'Finished episodes are held for your review.' ?></p>
    <?php if ($upcoming !== []): ?>
        <ul class="plain schedule-list"><?php foreach ($upcoming as $o): ?><li><?= $e(ScheduleService::local($o['start'])) ?> · <?= $e($o['schedule']['name']) ?><?= $o['blackout'] ? ' · skipped' : '' ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if (!$heartbeat['ok']): ?><p class="alert alert-warning notice-admin"><?= $e($heartbeat['detail']) ?> Runs start only once the cron job is installed.</p><?php endif; ?>
    <?php if (!$ready['allowed']): ?>
        <div class="alert alert-danger" role="alert">
            <p class="bad-text">Automatic runs cannot be turned on yet:</p>
            <ul><?php foreach ($ready['problems'] as $p): ?><li><?= $e($p) ?></li><?php endforeach; ?></ul>
        </div>
        <p><a href="<?= $e($url('/admin/setup')) ?>">Check provider setup</a></p>
    <?php else: ?>
        <form method="post" action="<?= $e($url('/admin/schedule/enable')) ?>" class="stack" data-once>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="plan" value="<?= $e($ready['token']) ?>">
            <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Allow automatic spending of up to <?= $e($m($ready['limits']['run'])) ?> per run and <?= $e($m($ready['limits']['monthly'])) ?> per month</span></label>
            <button class="btn btn-primary" type="submit">Confirm and turn on</button>
        </form>
    <?php endif; ?>
</section>
</div>
<p><a class="btn btn-outline-secondary" href="<?= $e($url('/admin/schedule')) ?>">Back to the schedule</a></p>
