<?php
use MorningBrief\Domain\Budget\Money;
$money = static fn (int $m): string => Money::gbpFromMicros((int) (ceil($m / 10000) * 10000));
$about = static fn (int $m): string => Money::gbpFromMicros(max($m > 0 ? 10000 : 0, (int) (round($m / 10000) * 10000)));
$q = $quote;
?>
<?php $head = ['filter', 'Deal and advert filter', 'Check the cost before OpenAI classifies this run\'s feed items.']; include __DIR__ . '/page-header.php'; ?>
<p class="alert alert-warning notice-admin">This classifies headlines and feed summaries. It does not research the stories or write a script. Nothing is kept or dropped if the classification fails.</p>
<?php if ($mock): ?><p class="alert alert-warning notice-admin">This local preview uses a mock OpenAI endpoint.</p><?php endif; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<div class="confirm-layout">
<section class="card live-feeds confirm-summary" aria-label="Cost estimate">
    <h2><i class="fa-solid fa-coins" aria-hidden="true"></i> Estimated cost</h2>
    <p class="live-draft-total">About <?= $e($about((int) $q['typical_micros'])) ?></p>
    <p>At most <?= $e($money((int) $q['max_micros'])) ?> will be reserved, including headroom. Actual spend is recorded from the tokens OpenAI reports.</p>
    <ul class="live-feed-list">
        <li>
            <strong>Classification · <?= $e($q['model'] ?: 'no model') ?></strong>
            <span><?= count($q['calls']) ?> request<?= count($q['calls']) === 1 ? '' : 's' ?> · <?= (int) $q['items'] ?> item<?= (int) $q['items'] === 1 ? '' : 's' ?> · about <?= $e($about((int) $q['typical_micros'])) ?> · at most <?= $e($money((int) $q['max_micros'])) ?></span>
        </li>
    </ul>
    <?php if ((int) $q['cached'] > 0): ?><p class="muted-admin"><?= (int) $q['cached'] ?> item<?= (int) $q['cached'] === 1 ? '' : 's' ?> already classified will be reused at no cost.</p><?php endif; ?>
    <?php if ($q['model'] !== '' && $q['model'] !== $q['research_model']): ?><p class="muted-admin">The estimate uses the research price stored in setup, because that is the price on file for classification.</p><?php endif; ?>
    <?php if ($q['warning'] && $q['allowed']): ?><p class="bad-text">The maximum for this filter would pass your spending warning threshold.</p><?php endif; ?>
</section>
<section class="card setup-card">
    <h2><i class="fa-solid fa-filter" aria-hidden="true"></i> What will be classified</h2>
    <p><?= (int) $q['items'] ?> item<?= (int) $q['items'] === 1 ? '' : 's' ?> will be sent in batches of up to <?= \MorningBrief\Application\DealFilterService::ITEMS_PER_CALL ?>. Feed text is treated as untrusted. A deal or advert is left out of automatic selection and stays visible so you can include it before research.</p>
    <p class="muted-admin">Keep the page open while it works. If you leave, reopen the run inspector to continue.</p>
    <?php if (!$q['allowed']): ?>
        <div class="alert alert-danger" role="alert">
            <p class="bad-text">This filter cannot start:</p>
            <ul><?php foreach ($q['reasons'] as $reason): ?><li><?= $e($reason) ?></li><?php endforeach; ?></ul>
        </div>
        <p><a href="<?= $e($url('/admin/setup')) ?>">Check provider setup</a></p>
    <?php else: ?>
        <form method="post" action="<?= $e($url('/admin/runs/' . $run['public_id'] . '/deal-filter')) ?>" class="stack" data-once>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="plan" value="<?= $e($q['token']) ?>">
            <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Spend up to <?= $e($money((int) $q['max_micros'])) ?> on OpenAI for this filter</span></label>
            <button class="btn btn-primary" type="submit">Confirm and start</button>
        </form>
    <?php endif; ?>
</section>
</div>
<p><a class="btn btn-outline-secondary" href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to the run inspector</a></p>
