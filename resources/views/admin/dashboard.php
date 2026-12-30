<?php
use MorningBrief\Application\AutomationService;
use MorningBrief\Application\ScheduleService;
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Http\AdminUi;

$s = $stats;
$c = $s['charts'];
$gbp = static fn (int $m): string => Money::gbpFromMicros($m);
$on = $automation['enabled'] === true;
$ready = $next_run !== null ? ScheduleService::local($next_run['ready'], 'H:i') : (string) ($schedule['target_local'] ?? '07:00');
$avg = $s['avg_duration'] === null ? '—' : ($s['avg_duration'] >= 60000 ? intdiv($s['avg_duration'], 60000) . 'm ' : '') . intdiv($s['avg_duration'] % 60000, 1000) . 's';
$configured = count(array_filter($overview, static fn (array $o): bool => $o['missing'] === []));
$chart = static function (string $type, ?array $data, string $label, string $empty) use ($e): void {
    if ($data === null || $data['values'] === [] || array_sum($data['values']) <= 0) { ?>
        <div class="chart-empty"><?= AdminUi::icon('chart-simple') ?><p><?= $e($empty) ?></p></div>
    <?php } else { ?>
        <div class="chart-box chart-<?= $e($type) ?>"><canvas data-chart="<?= $e($type) ?>" data-series="<?= $e((string) json_encode($data)) ?>" role="img" aria-label="<?= $e($label) ?>"></canvas></div>
    <?php }
};
?>
<header class="page-header page-head">
    <span class="page-icon"><?= AdminUi::icon('chart-pie') ?></span>
    <div class="page-header-text">
        <h1>Today’s edition</h1>
        <p>Your newsroom at a glance: production, spending and what comes next.</p>
    </div>
    <div class="page-actions">
        <form method="post" action="<?= $e($url('/admin/runs/live')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" class="btn btn-primary"><?= AdminUi::icon('play') ?> Start live-feed run</button>
        </form>
        <form method="post" action="<?= $e($url('/admin/runs')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button class="btn btn-outline-primary" type="submit" title="Queue a review run"><?= AdminUi::icon('flask') ?> Generate episode</button>
        </form>
        <form method="post" action="<?= $e($url('/admin/worker')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button class="btn btn-outline-secondary" type="submit"><?= AdminUi::icon('gears') ?> Run worker now</button>
        </form>
    </div>
</header>
<?php if (!empty($worker_notice)): ?>
    <p class="alert alert-info notice-admin" role="status" data-toast><?= $e($worker_notice) ?></p>
<?php endif; ?>
<p class="muted-admin small">Run worker now processes queued stages of manual runs for a short time. Scheduled runs are produced by the cron job.</p>

<?php if ($active_run !== null): ?>
    <div class="alert alert-info d-flex flex-wrap gap-2 align-items-center justify-content-between">
        <span><?= AdminUi::icon('circle-notch', 'fa-spin') ?> In progress: <strong><?= $e($active_run['name']) ?></strong> · <?= $e(AutomationService::STAGES[$active_run['stage']] ?? $active_run['stage']) ?></span>
        <a class="btn btn-sm btn-primary" href="<?= $e($url('/admin/runs/' . $active_run['run_public_id'])) ?>">Follow run</a>
    </div>
<?php endif; ?>

<section class="row g-3 stat-row metrics" aria-label="Key figures">
    <div class="col-6 col-xl-3"><div class="card stat-card"><span class="stat-icon tone-info"><?= AdminUi::icon('podcast') ?></span><div><p>Published episodes</p><strong data-count="<?= (int) $published_count ?>"><?= (int) $published_count ?></strong><small><?= (int) $s['stories'] ?> stories reported</small></div></div></div>
    <div class="col-6 col-xl-3"><div class="card stat-card"><span class="stat-icon tone-success"><?= AdminUi::icon('sterling-sign') ?></span><div><p>Month spend</p><strong><?= $e($gbp((int) $spend_micros)) ?></strong><small><?= $s['monthly'] ? (int) $s['pct'] . '% of ' . $e($gbp($s['monthly'])) : 'No monthly limit set' ?></small></div></div></div>
    <div class="col-6 col-xl-3"><div class="card stat-card"><span class="stat-icon tone-warning"><?= AdminUi::icon('clock') ?></span><div><p>Ready target</p><strong><?= $e($ready) ?></strong><small><?= $next_run !== null ? $e(ScheduleService::local($next_run['ready'], 'D j M')) : 'Default target' ?></small></div></div></div>
    <div class="col-6 col-xl-3"><div class="card stat-card"><span class="stat-icon tone-purple"><?= AdminUi::icon('stopwatch') ?></span><div><p>Average length</p><strong><?= $e($avg) ?></strong><small><?= (int) $s['runs_30'] ?> runs in 30 days</small></div></div></div>
</section>

<div class="row g-4 dash-row">
    <div class="col-xl-8">
        <section class="card setup-card h-100">
            <div class="card-title-row"><h2><?= AdminUi::icon('chart-line') ?> Spending over time</h2><?= AdminUi::badge('spend', $gbp($s['spend_30']) . ' in 30 days', 'info') ?></div>
            <p class="card-hint">Settled provider costs for each of the last 30 days.</p>
            <?php $chart('spend', $c['spend'], 'Spending over the last 30 days, totalling ' . $gbp($s['spend_30']), 'No spending yet. Costs appear here after your first paid step.'); ?>
        </section>
    </div>
    <div class="col-xl-4">
        <section class="card setup-card h-100">
            <div class="card-title-row"><h2><?= AdminUi::icon('wallet') ?> Budget usage</h2><a class="small" href="<?= $e($url('/admin/budgets')) ?>">Details</a></div>
            <p class="card-hint">This month’s spending against your monthly limit.</p>
            <?php if ($c['budget'] === null): ?>
                <div class="chart-empty"><?= AdminUi::icon('wallet') ?><p>Set a monthly limit to track budget usage.</p><a class="btn btn-sm btn-primary" href="<?= $e($url('/admin/setup?step=budget')) ?>">Set limits</a></div>
            <?php else: ?>
                <div class="chart-donut">
                    <?php $chart('budget', $c['budget'], 'Budget usage: ' . (int) $s['pct'] . '% used', 'No budget data.'); ?>
                    <div class="chart-center"><strong><?= (int) $s['pct'] ?>%</strong><span>used</span></div>
                </div>
                <p class="text-center muted-admin small mb-0"><?= $e($gbp($s['used'])) ?> of <?= $e($gbp($s['monthly'])) ?><?= $s['reserved'] > 0 ? ' · ' . $e($gbp($s['reserved'])) . ' reserved' : '' ?></p>
            <?php endif; ?>
        </section>
    </div>
</div>

<div class="row g-4 dash-row">
    <div class="col-lg-6 col-xxl-4">
        <section class="card setup-card h-100">
            <h2><?= AdminUi::icon('chart-column') ?> Run history</h2>
            <p class="card-hint">Runs started each day over the last 30 days.</p>
            <?php $chart('runs', $c['runs'], (int) $s['runs_30'] . ' runs in the last 30 days', 'No runs in the last 30 days.'); ?>
        </section>
    </div>
    <div class="col-lg-6 col-xxl-4">
        <section class="card setup-card h-100">
            <h2><?= AdminUi::icon('stopwatch') ?> Episode durations</h2>
            <p class="card-hint">Length in minutes of your latest published episodes.</p>
            <?php $chart('durations', $c['durations'], 'Durations of the latest published episodes', 'Publish an episode to compare lengths.'); ?>
        </section>
    </div>
    <div class="col-lg-6 col-xxl-4">
        <section class="card setup-card h-100">
            <h2><?= AdminUi::icon('coins') ?> Cost per run</h2>
            <p class="card-hint">What each recent paid run cost<?= $s['per_run'] ? ', against the ' . $e($gbp($s['per_run'])) . ' limit' : '' ?>.</p>
            <?php $chart('costs', $c['costs'], 'Cost of each recent paid run', 'No paid runs yet.'); ?>
        </section>
    </div>
    <div class="col-lg-6 col-xxl-4">
        <section class="card setup-card h-100">
            <h2><?= AdminUi::icon('chart-pie') ?> Where money goes</h2>
            <p class="card-hint">Spending by service over the last 30 days.</p>
            <?php $chart('kinds', $c['kinds'], 'Spending by service over the last 30 days', 'Nothing spent in the last 30 days.'); ?>
        </section>
    </div>
    <div class="col-lg-6 col-xxl-4">
        <section class="card setup-card h-100">
            <div class="card-title-row"><h2><?= AdminUi::icon('route') ?> Generation timeline</h2><?php if ($run): ?><?= AdminUi::badge((string) $run['state']) ?><?php endif; ?></div>
            <?php if (!$run): ?>
                <div class="chart-empty"><?= AdminUi::icon('play') ?><p>No run yet. Generate an episode to enqueue a durable run. Paid stages stay blocked until setup.</p></div>
            <?php else: ?>
                <p class="card-hint">Run <?= $e($run['public_id']) ?> is <?= $e($run['state']) ?>. Current stage: <?= $e($run['current_stage'] ?? 'Idle') ?>.</p>
                <?php if (FeedMode::isLiveFeeds($run)): ?><p class="muted-admin small"><?= ($run['mode'] ?? '') === 'automatic' ? 'Scheduled automatic run using real news.' : 'Live-feed run: real news, stopping after selection.' ?></p><?php endif; ?>
                <?php if (!empty($run['error_summary'])): ?><p class="alert alert-danger error"><?= $e($run['error_summary']) ?></p><?php endif; ?>
                <ol class="stage-chips">
                <?php foreach ($stages as $st): ?>
                    <li class="tone-<?= AdminUi::tone((string) $st['state']) ?>" title="<?= $e(AdminUi::label((string) $st['state'])) ?>"><?= $e(AdminUi::label((string) $st['stage_key'])) ?></li>
                <?php endforeach; ?>
                </ol>
                <p class="mb-0"><a class="btn btn-sm btn-outline-primary" href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>">Open run inspector</a></p>
            <?php endif; ?>
        </section>
    </div>
    <div class="col-lg-6 col-xxl-4">
        <section class="card setup-card h-100" id="automation">
            <div class="card-title-row"><h2><?= AdminUi::icon('robot') ?> Automatic runs</h2><?= AdminUi::badge($on ? ($paused ? 'paused' : 'on') : 'off') ?></div>
            <p class="card-hint"><?= $on ? ($paused ? 'On, with new runs paused.' : 'On.') : 'Off.' ?>
                <?php if ($next_run !== null): ?>Next: <?= $e($next_run['schedule']['name']) ?>, <?= $e(ScheduleService::local($next_run['start'])) ?> UK time.<?php endif; ?></p>
            <?php if ($upcoming === []): ?>
                <p class="empty empty-state">No scheduled runs are coming up.</p>
            <?php else: ?>
                <ul class="plain timeline-list">
                <?php foreach ($upcoming as $o): ?>
                    <li><strong><?= $e(ScheduleService::local($o['start'])) ?></strong> <?= $e($o['schedule']['name']) ?><?= $o['blackout'] ? ' ' . AdminUi::badge('skipped', 'Skipped', 'secondary') : '' ?></li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p class="small <?= $heartbeat['ok'] ? 'ok-text' : 'muted-admin' ?>"><?= AdminUi::icon($heartbeat['ok'] ? 'circle-check' : 'circle-info') ?> <?= $e($heartbeat['detail']) ?></p>
            <p class="mb-0"><a class="btn btn-sm btn-outline-primary" href="<?= $e($url('/admin/schedule')) ?>">Manage the schedule</a></p>
        </section>
    </div>
</div>

<div class="row g-4 dash-row">
    <div class="col-xl-8">
        <section class="card setup-card table-card h-100">
            <div class="card-title-row"><h2><?= AdminUi::icon('list') ?> Recent runs</h2><a class="small" href="<?= $e($url('/admin/runs')) ?>">All runs</a></div>
            <?php if ($s['recent'] === []): ?>
                <p class="empty empty-state">No runs yet.</p>
            <?php else: ?>
            <table class="table table-hover align-middle data" data-table data-page-length="6">
                <thead><tr><th>Run</th><th data-priority="20000">Started</th><th data-priority="1">Outcome</th><th data-priority="30000">Stage</th><th>Cost</th></tr></thead>
                <tbody>
                <?php foreach ($s['recent'] as $r): ?>
                    <tr>
                        <td><a class="fw-semibold" href="<?= $e($url('/admin/runs/' . $r['public_id'])) ?>"><?= $e((string) ($r['auto_name'] ?: $r['local_date'])) ?></a><br><span class="muted-admin small"><?= $e(FeedMode::label($r['feed_mode'] ?? null)) ?> · <?= $e((string) $r['mode']) ?></span></td>
                        <td class="text-nowrap" data-order="<?= $e((string) $r['created_at']) ?>"><?= $e(AdminUi::when((string) $r['created_at'], 'j M H:i')) ?></td>
                        <td><?= AdminUi::badge((string) $r['outcome'], AutomationService::LABELS[$r['outcome']] ?? null) ?></td>
                        <td><?= $e(AdminUi::label((string) ($r['current_stage'] ?? ''))) ?></td>
                        <td class="text-nowrap" data-order="<?= (int) $r['cost'] ?>"><?= $e($gbp((int) $r['cost'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>
    </div>
    <div class="col-xl-4">
        <section class="card setup-card h-100">
            <div class="card-title-row"><h2><?= AdminUi::icon('cubes') ?> Providers</h2><?= AdminUi::badge($configured === count($overview) ? 'ok' : 'warning', $configured . ' of ' . count($overview) . ' ready') ?></div>
            <ul class="plain provider-list">
            <?php foreach ($overview as $o): ?>
                <li><span><?= $e($o['label']) ?></span><?= $o['missing'] === [] ? AdminUi::badge('ok', 'Ready') : AdminUi::badge('missing', count($o['missing']) . ' missing', 'warning') ?></li>
            <?php endforeach; ?>
            </ul>
            <details class="small mb-3">
                <summary>Adapters</summary>
                <ul class="plain muted-admin mt-2">
                <?php foreach ($adapters as $kind => $adapter): ?>
                    <li><?= $e($kind) ?> · <?= $e($adapter['identity']) ?><?= $adapter['fixture'] ? ' · fixture' : '' ?><?= $adapter['credentials_present'] ? '' : ' · credentials absent' ?></li>
                <?php endforeach; ?>
                </ul>
            </details>
            <div class="mini-stats">
                <a href="<?= $e($url('/admin/sources')) ?>"><strong><?= (int) $s['feeds'] ?></strong><span>Live feeds</span></a>
                <a href="<?= $e($url('/admin/topics')) ?>"><strong><?= (int) $s['topics'] ?></strong><span>Topics on</span></a>
            </div>
            <a class="btn btn-sm btn-outline-primary" href="<?= $e($url('/admin/setup')) ?>">Provider setup</a>
        </section>
    </div>
</div>
