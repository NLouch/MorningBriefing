<header class="page-head">
    <div>
        <p class="kicker">Overview</p>
        <h1>Today’s edition</h1>
    </div>
    <form method="post" action="<?= $e($url('/admin/runs')) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button type="submit">Generate episode</button>
    </form>
</header>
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
