<?php
use MorningBrief\Domain\Budget\Money;
$money = static fn (int $m): string => Money::gbpFromMicros((int) (ceil($m / 10000) * 10000));
$about = static fn (int $m): string => Money::gbpFromMicros(max($m > 0 ? 10000 : 0, (int) (round($m / 10000) * 10000)));
$q = $quote;
$plan = $q['plan'];
$groups = ['research' => 'Research', 'script' => 'Script'];
?>
<?php $head = ['file-pen', 'Live research and script', 'Check the cost before OpenAI researches and writes this episode.']; include __DIR__ . '/page-header.php'; ?>
<p class="alert alert-warning notice-admin">This creates a live draft for review in the newsroom. It is not published. Audio needs its own confirmation afterwards.</p>
<?php if ($mock): ?><p class="alert alert-warning notice-admin">This local preview uses a mock OpenAI endpoint.</p><?php endif; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<div class="confirm-layout">
<section class="card live-feeds confirm-summary" aria-label="Cost estimate">
    <h2><i class="fa-solid fa-coins" aria-hidden="true"></i> Estimated cost</h2>
    <p class="live-draft-total">About <?= $e($about($q['typical_micros'])) ?></p>
    <p>At most <?= $e($money($q['max_micros'])) ?> will be reserved, including headroom. Actual spend is recorded from the tokens OpenAI reports.</p>
    <ul class="live-feed-list">
    <?php foreach ($groups as $role => $label):
        $calls = array_values(array_filter($q['calls'], static fn (array $c): bool => $c['role'] === $role));
        if ($calls === []) { continue; } ?>
        <li>
            <strong><?= $e($label) ?> · <?= $e($plan['models'][$role] ?: 'no model') ?></strong>
            <span><?= count($calls) ?> request<?= count($calls) === 1 ? '' : 's' ?> · about <?= number_format(array_sum(array_column($calls, 'typical_tokens'))) ?> tokens · about <?= $e($about(array_sum(array_column($calls, 'typical_micros')))) ?> · at most <?= $e($money(array_sum(array_column($calls, 'max_micros')))) ?></span>
        </li>
    <?php endforeach; ?>
    </ul>
    <?php if ($q['warning'] && $q['allowed']): ?><p class="bad-text">The maximum for this draft would pass your spending warning threshold.</p><?php endif; ?>
</section>
<section class="card setup-card">
    <h2><i class="fa-solid fa-pen-nib" aria-hidden="true"></i> What will be written</h2>
    <p><?= count($plan['stories']) ?> included <?= count($plan['stories']) === 1 ? 'story' : 'stories' ?>. Research uses the headlines and excerpts from your feeds. Where a feed gives little text, a short excerpt of the article page is added if the publisher allows it. The draft may be shorter than the <?= (int) $plan['target_minutes'] ?>-minute target.</p>
    <?php if (isset($plan['weather'])): ?><p>A short weather forecast for <?= $e($plan['weather']['location']['place']) ?> from the Met Office will be added before the sign-off. The forecast uses the free Met Office plan and costs nothing. If it cannot be fetched, the segment is left out.</p><?php endif; ?>
    <?php if ($plan['skipped'] > 0): ?><p class="muted-admin"><?= (int) $plan['skipped'] ?> included <?= $plan['skipped'] === 1 ? 'story is' : 'stories are' ?> left out because of exclusions, missing source text or the limit of <?= \MorningBrief\Application\LiveDraftService::MAX_STORIES ?> stories.</p><?php endif; ?>
    <?php if ($plan['stories'] !== []): ?>
    <ol><?php foreach ($plan['stories'] as $s): ?><li><?= $e($s['title']) ?></li><?php endforeach; ?></ol>
    <?php endif; ?>
    <p class="muted-admin">Keep the page open while it works. If you leave, reopen the run inspector to continue.</p>
    <?php if (!$q['allowed']): ?>
        <div class="alert alert-danger" role="alert">
            <p class="bad-text">This draft cannot start:</p>
            <ul><?php foreach ($q['reasons'] as $reason): ?><li><?= $e($reason) ?></li><?php endforeach; ?></ul>
        </div>
        <p><a href="<?= $e($url('/admin/setup')) ?>">Check provider setup</a></p>
    <?php else: ?>
        <form method="post" action="<?= $e($url('/admin/runs/' . $run['public_id'] . '/live-draft')) ?>" class="stack" data-once>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="plan" value="<?= $e($q['token']) ?>">
            <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Spend up to <?= $e($money($q['max_micros'])) ?> on OpenAI for this run</span></label>
            <button class="btn btn-primary" type="submit">Confirm and start</button>
        </form>
    <?php endif; ?>
</section>
</div>
<p><a class="btn btn-outline-secondary" href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to the run inspector</a></p>
