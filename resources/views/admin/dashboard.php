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
<p class="muted-admin">Run worker now processes queued stages of manual runs for a short time. Scheduled runs are produced by the cron job.</p>
<section class="metrics">
    <article><p>Ready target</p><strong><?= $e($next_run !== null ? \MorningBrief\Application\ScheduleService::local($next_run['ready'], 'H:i') : (string) ($schedule['target_local'] ?? '07:00')) ?></strong></article>
    <article><p>Published episodes</p><strong><?= (int) $published_count ?></strong></article>
    <article><p>Month spend</p><strong><?= $e(\MorningBrief\Domain\Budget\Money::gbpFromMicros((int) $spend_micros)) ?></strong></article>
    <article><p>Current stage</p><strong><?= $e($run['current_stage'] ?? 'Idle') ?></strong></article>
</section>
<section class="panel" id="automation">
    <h2>Automatic runs</h2>
    <p><?= $automation['enabled'] === true ? ($paused ? 'On, with new runs paused.' : 'On.') : 'Off.' ?>
        <?php if ($next_run !== null): ?>Next: <?= $e($next_run['schedule']['name']) ?>, <?= $e(\MorningBrief\Application\ScheduleService::local($next_run['start'])) ?> UK time.<?php endif; ?></p>
    <?php if ($active_run !== null): ?><p>In progress: <a href="<?= $e($url('/admin/runs/' . $active_run['run_public_id'])) ?>"><?= $e($active_run['name']) ?></a> · <?= $e(\MorningBrief\Application\AutomationService::STAGES[$active_run['stage']] ?? $active_run['stage']) ?></p><?php endif; ?>
    <p class="<?= $heartbeat['ok'] ? 'ok-text' : 'muted-admin' ?>"><?= $e($heartbeat['detail']) ?></p>
    <p><a href="<?= $e($url('/admin/schedule')) ?>">Manage the schedule</a></p>
</section>
<section class="panel">
    <h2>Generation timeline</h2>
    <?php if (!$run): ?>
        <p>No run yet. Generate an episode to enqueue a durable run. Paid stages stay blocked until setup.</p>
    <?php else: ?>
        <p>Run <?= $e($run['public_id']) ?> is <?= $e($run['state']) ?>.</p>
        <?php if (\MorningBrief\Domain\Pipeline\FeedMode::isLiveFeeds($run)): ?><p class="muted-admin"><?= ($run['mode'] ?? '') === 'automatic' ? 'Scheduled automatic run using real news.' : 'Live-feed run: real news, stopping after selection.' ?></p><?php endif; ?>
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
