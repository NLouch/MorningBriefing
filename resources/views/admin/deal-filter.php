<?php
$df = $deal_filter ?? null;
if ($df === null) {
    return;
}
$row = $df['filter'] ?? null;
if ($row === null || ($row['state'] ?? '') === 'skipped') {
    return;
}
$dfUrl = $url('/admin/runs/' . $run['public_id'] . '/deal-filter');
$pr = $df['progress'];
?>
<section class="card live-feeds" id="deal-filter" aria-label="Deal and advert filter">
    <p class="live-kicker">Deal and advert filter</p>
    <h2>Filter out anything like deals or adverts</h2>
    <p>Each candidate is classified from its headline and feed summary. Genuine news, including a product launch, a review, a company announcement, or a report that a price changed or stayed the same, is kept. Deals, discounts, sponsored posts and adverts are left out of selection.</p>
    <?php if (!empty($df['mock'])): ?><p class="alert alert-warning notice-admin">This local preview uses a mock OpenAI endpoint.</p><?php endif; ?>
    <?php if ($row['state'] === 'pending'): ?>
        <p>Selection is waiting. Review the estimated cost before anything is spent. Items already classified on an earlier run are reused and are not paid for again.</p>
        <p><a class="btn btn-primary" href="<?= $e($dfUrl) ?>">Review cost</a></p>
    <?php elseif ($row['state'] === 'active'): $pr = $df['progress']; ?>
        <form method="post" action="<?= $e($dfUrl . '/advance') ?>" class="live-draft-progress" data-deal-filter data-done="<?= (int) $pr['done'] ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <p role="status" aria-live="polite" data-deal-filter-label><?= $e($pr['label']) ?></p>
            <progress max="<?= (int) $pr['total'] ?>" value="<?= (int) $pr['done'] ?>" aria-label="Deal filter progress"></progress>
            <button type="submit" class="btn btn-outline-secondary text-btn">Check progress</button>
        </form>
        <p class="muted-admin"><?= (($automatic['state'] ?? '') === 'active') ? 'The cron job is carrying this run forward. You can close this page.' : 'Keep this page open. Progress updates automatically.' ?></p>
    <?php elseif ($row['state'] === 'failed'): ?>
        <p class="alert alert-danger error" role="alert"><?= $e((string) $row['error_summary']) ?></p>
        <p>No item was kept or dropped. Selection has not started.</p>
        <?php if (empty($automatic) || ($automatic['state'] ?? '') !== 'active'): ?>
            <p><a class="btn btn-primary" href="<?= $e($dfUrl) ?>">Review cost to try again</a></p>
        <?php endif; ?>
    <?php elseif ($row['state'] === 'done'): ?>
        <p class="alert alert-success ok-text"><?= (int) $df['filtered'] ?> item<?= (int) $df['filtered'] === 1 ? '' : 's' ?> filtered as deals or adverts. They stay listed below so you can include one before research starts.</p>
    <?php endif; ?>
</section>
