<header class="page-head">
    <div>
        <p class="kicker">Overview</p>
        <h1>Today’s edition</h1>
    </div>
    <div class="page-actions">
        <form method="post" action="<?= $e($url('/admin/runs')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit">Generate episode</button>
        </form>
        <form method="post" action="<?= $e($url('/admin/runs/live')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" class="text-btn">Start live-feed run</button>
        </form>
        <form method="post" action="<?= $e($url('/admin/worker')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit">Run worker now</button>
        </form>
    </div>
</header>
<?php if (!empty($worker_notice)): ?>
    <p class="notice-admin"><?= $e($worker_notice) ?></p>
<?php endif; ?>
<p class="muted-admin">Run worker now does the same one-off pass as the future cron job: it checks the schedule, then processes queued stages for a short time. Use it until cron is installed. Paid stages stay blocked.</p>
<section class="metrics">
    <article><p>Ready target</p><strong>07:00</strong></article>
    <article><p>Published episodes</p><strong><?= (int) $published_count ?></strong></article>
    <article><p>Month spend</p><strong><?= $e(\MorningBrief\Domain\Budget\Money::gbpFromMicros((int) $spend_micros)) ?></strong></article>
    <article><p>Current stage</p><strong><?= $e($run['current_stage'] ?? 'Idle') ?></strong></article>
</section>
<section class="panel">
    <h2>Generation timeline</h2>
    <?php if (!$run): ?>
        <p>No run yet. Generate an episode to enqueue a durable run. Paid stages stay blocked until setup.</p>
    <?php else: ?>
        <p>Run <?= $e($run['public_id']) ?> is <?= $e($run['state']) ?>.</p>
        <?php if (\MorningBrief\Domain\Pipeline\FeedMode::isLiveFeeds($run)): ?><p class="muted-admin">Live-feed run: real news, stopping after selection.</p><?php endif; ?>
        <p><a href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>">Open run inspector</a></p>
        <?php if (!empty($run['error_summary'])): ?><p class="error"><?= $e($run['error_summary']) ?></p><?php endif; ?>
    <?php endif; ?>
</section>
<section class="panel">
    <h2>Providers</h2>
    <ul class="plain">
        <?php foreach ($adapters as $kind => $adapter): ?>
            <li><?= $e($kind) ?> · <?= $e($adapter['identity']) ?><?= $adapter['fixture'] ? ' · fixture' : '' ?><?= $adapter['credentials_present'] ? '' : ' · credentials absent' ?></li>
        <?php endforeach; ?>
    </ul>
</section>
