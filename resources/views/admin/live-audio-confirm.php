<?php
use MorningBrief\Application\LiveAudioService;
use MorningBrief\Domain\Budget\Money;
$q = $quote;
$sample = $q['kind'] === 'sample';
$up = static fn (int $m): string => Money::gbpFromMicros((int) (ceil($m / 10000) * 10000));
$about = static fn (int $m): string => $m > 0 && $m < 10000 ? 'under £0.01' : Money::gbpFromMicros((int) (round($m / 10000) * 10000));
$plan = $q['plan'];
?>
<?php $head = ['microphone-lines', $sample ? 'Voice sample' : 'Review audio', 'Check the cost before ElevenLabs voices these lines.']; include __DIR__ . '/page-header.php'; ?>
<p class="alert alert-warning notice-admin"><?= $sample ? 'Both presenters read the same short line so you can hear the voices.' : 'This voices the live draft as an unmastered review mix. It stays in the newsroom and is not published.' ?></p>
<?php if ($mock): ?><p class="alert alert-warning notice-admin">This local preview uses a mock ElevenLabs endpoint.</p><?php endif; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<div class="confirm-layout">
<section class="card live-feeds confirm-summary" aria-label="Cost estimate">
    <h2><i class="fa-solid fa-coins" aria-hidden="true"></i> Estimated cost</h2>
    <p class="live-draft-total"><?= $q['paid'] === 0 ? '£0.00' : 'About ' . $e($about($q['typical_micros'])) ?></p>
    <p><?= (int) $q['paid'] ?> line<?= $q['paid'] === 1 ? '' : 's' ?> · <?= number_format($q['chars']) ?> characters · at most <?= $e($up($q['max_micros'])) ?> reserved, including headroom.</p>
    <?php if ($q['kept'] > 0): ?><p><?= (int) $q['kept'] ?> finished clip<?= $q['kept'] === 1 ? ' is' : 's are' ?> kept and will not be paid for again.</p><?php endif; ?>
    <?php if ($q['reused'] > 0): ?><p><?= (int) $q['reused'] ?> matching clip<?= $q['reused'] === 1 ? '' : 's' ?> already stored will be reused at no cost.</p><?php endif; ?>
    <p class="muted-admin">This run has spent <?= $e($about($q['spent_micros'])) ?> so far<?= $q['run_limit'] !== null ? ' of its ' . $e(Money::gbpFromMicros($q['run_limit'])) . ' per-run limit' : '' ?>.</p>
    <?php if ($q['warning'] && $q['allowed']): ?><p class="bad-text">The maximum for this audio would pass your spending warning threshold.</p><?php endif; ?>
</section>
<section class="card setup-card">
    <h2><i class="fa-solid fa-headphones" aria-hidden="true"></i> Voices</h2>
    <p>Model <?= $e($plan['model'] ?: 'not set') ?></p>
    <ul>
    <?php foreach (['A', 'B'] as $slot): $v = $plan['voices'][$slot] ?? null; ?>
        <li>Presenter <?= $slot ?>: <?= $e($v === null ? 'not set' : $v['name']) ?></li>
    <?php endforeach; ?>
    </ul>
    <?php if ($sample): ?><p>Sample text: “<?= $e(LiveAudioService::SAMPLE_TEXT) ?>”</p><?php else: ?><p class="muted-admin">Clips are joined in script order with <?= (int) $plan['gap_ms'] ?> ms gaps. Keep the page open while it works. If you leave, reopen the run inspector to continue.</p><?php endif; ?>
    <?php if (!$q['allowed']): ?>
        <div class="alert alert-danger" role="alert">
            <p class="bad-text">This audio cannot start:</p>
            <ul><?php foreach ($q['reasons'] as $reason): ?><li><?= $e($reason) ?></li><?php endforeach; ?></ul>
        </div>
        <p><a href="<?= $e($url('/admin/setup')) ?>">Check provider setup</a></p>
    <?php else: ?>
        <form method="post" action="<?= $e($url('/admin/runs/' . $run['public_id'] . '/live-audio/' . $q['kind'])) ?>" class="stack" data-once>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="plan" value="<?= $e($q['token']) ?>">
            <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span><?= $q['paid'] === 0 ? 'Continue without new spending' : 'Spend up to ' . $e($up($q['max_micros'])) . ' on ElevenLabs for this run' ?></span></label>
            <button class="btn btn-primary" type="submit">Confirm and start</button>
        </form>
    <?php endif; ?>
</section>
</div>
<p><a class="btn btn-outline-secondary" href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to the run inspector</a></p>
