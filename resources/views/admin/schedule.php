<?php
use MorningBrief\Application\AutomationService;
use MorningBrief\Http\AdminUi;
use MorningBrief\Application\ScheduleService;
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Schedule\Recurrence;
$on = $automation['enabled'] === true;
$hidden = static fn (string $action, int $id = 0): string => '<input type="hidden" name="_csrf" value="' . $e($csrf) . '"><input type="hidden" name="action" value="' . $action . '">' . ($id > 0 ? '<input type="hidden" name="id" value="' . $id . '">' : '');
$oldAction = (string) (is_string($old['action'] ?? null) ? $old['action'] : '');
$oldId = (int) (is_string($old['id'] ?? null) ? $old['id'] : 0);
?>
<?php $head = ['calendar-check', 'Schedule', 'Decide when episodes are made and whether they run automatically.']; include __DIR__ . '/page-header.php'; ?>
<?php include __DIR__ . '/settings-notice.php'; ?>

<div class="setup-grid setup-grid-wide">
<section class="card setup-card" id="automation">
    <div class="card-title-row"><h2><i class="fa-solid fa-robot" aria-hidden="true"></i> Automatic runs</h2><?= AdminUi::badge($on ? 'on' : 'off') ?></div>
    <?php if ($on): ?>
        <p class="alert alert-success ok-text">Automatic runs are on<?= $paused ? ', but new runs are paused' : '' ?>.</p>
        <?php if (is_array($automation['limits'])): ?><p class="muted-admin">Confirmed limits: <?= $e(Money::gbpFromMicros((int) $automation['limits']['run'])) ?> per run and <?= $e(Money::gbpFromMicros((int) $automation['limits']['monthly'])) ?> per month.</p><?php endif; ?>
        <?php if ($raised): ?><p class="bad-text">Your budget limits were raised after you confirmed them. New runs wait until you <a href="<?= $e($url('/admin/schedule/enable')) ?>">confirm the new limits</a>.</p><?php endif; ?>
        <form method="post"><?= $hidden('disable') ?><button type="submit" class="btn btn-outline-secondary text-btn">Turn off automatic runs</button></form>
    <?php else: ?>
        <p class="alert alert-secondary">Automatic runs are off. Nothing is produced or spent until you turn them on.</p>
        <p><a class="btn btn-primary" href="<?= $e($url('/admin/schedule/enable')) ?>">Turn on automatic runs</a></p>
    <?php endif; ?>
    <form method="post" class="stack card-divider">
        <?= $hidden('options') ?>
        <label>When an episode passes its checks
            <select class="form-select" name="publish">
                <option value="review" <?= $automation['publish'] !== 'auto' ? 'selected' : '' ?>>Hold it for my review</option>
                <option value="auto" <?= $automation['publish'] === 'auto' ? 'selected' : '' ?>>Publish it automatically</option>
            </select>
        <small class="form-text">Review each episode yourself or let passing episodes go live.</small></label>
        <label>Cover art
            <select class="form-select" name="art">
                <option value="generate" <?= $automation['art'] !== 'fallback' ? 'selected' : '' ?>>Generate cover art</option>
                <option value="fallback" <?= $automation['art'] === 'fallback' ? 'selected' : '' ?>>Use the branded fallback cover</option>
            </select>
        <small class="form-text">Generated art costs extra. The fallback cover is free.</small></label>
        <button class="btn btn-primary" type="submit">Save options</button>
    </form>
</section>
<section class="card setup-card" id="global">
    <h2><i class="fa-solid fa-sliders" aria-hidden="true"></i> All scheduled runs</h2>
    <p class="card-hint">Settings shared by every scheduled run.</p>
    <form method="post" class="stack">
        <?= $hidden('global') ?>
        <label class="check check-card"><input class="form-check-input" type="checkbox" name="paused" value="1" <?= $paused ? 'checked' : '' ?>> <span>Pause new runs</span></label>
        <p class="muted-admin">A run already in progress carries on.</p>
        <label>If an episode is late
            <select class="form-select" name="late_policy">
                <option value="publish_late_labelled" <?= $late_policy === 'publish_late_labelled' ? 'selected' : '' ?>>Publish late and label it</option>
                <option value="hold" <?= $late_policy === 'hold' ? 'selected' : '' ?>>Hold it for review</option>
            </select>
        <small class="form-text">What to do when an episode misses its ready time.</small></label>
        <button class="btn btn-primary" type="submit">Save</button>
    </form>
</section>
</div>

<div class="setup-grid setup-grid-wide">
<section class="card setup-card" id="upcoming">
    <h2><i class="fa-solid fa-forward" aria-hidden="true"></i> Next scheduled runs</h2>
    <?php if ($upcoming === []): ?>
        <p class="empty empty-state">No scheduled runs are coming up.</p>
    <?php else: ?>
        <?php if (!$on || $paused): ?><p class="muted-admin">These will only run once automatic runs are on and not paused.</p><?php endif; ?>
        <ul class="plain schedule-list timeline-list">
        <?php foreach ($upcoming as $o): ?>
            <li><strong><?= $e(ScheduleService::local($o['start'])) ?></strong> · <?= $e($o['schedule']['name']) ?> · ready by <?= $e(ScheduleService::local($o['ready'], 'H:i')) ?> · <?= (int) $o['schedule']['hours_back'] ?> hours back<?= $o['blackout'] ? ' · <span class="bad-text">skipped, blackout date</span>' : '' ?></li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<?php if ($recent !== []): ?>
<section class="card setup-card" id="recent">
    <h2><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> Recent automatic runs</h2>
    <ul class="plain schedule-list">
    <?php foreach ($recent as $a):
        $state = $a['state'] === 'held' && $a['finish_state'] === 'published' ? 'published' : $a['state']; ?>
        <li>
            <strong><?= $e(ScheduleService::local($a['start_at'])) ?> · <?= $e($a['name']) ?></strong>
            <?= AdminUi::badge((string) $state, AutomationService::LABELS[$state] ?? (string) $state) ?><?= (int) $a['late'] ? ' ' . AdminUi::badge('late') : '' ?> 
            <?php if ($a['state'] === 'active'): ?> · <?= $e(AutomationService::STAGES[$a['stage']] ?? $a['stage']) ?><?php endif; ?>
            <?php if ($a['run_public_id']): ?> · <a href="<?= $e($url('/admin/runs/' . $a['run_public_id'])) ?>">Open run</a><?php endif; ?>
            <?php if (!empty($a['summary'])): ?><br><span class="muted-admin"><?= $e($a['summary']) ?></span><?php endif; ?>
            <?php if ($a['state'] === 'active'): ?>
                <form method="post" class="schedule-cancel"><?= $hidden('cancel', (int) $a['id']) ?>
                    <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Stop this run</span></label>
                    <button type="submit" class="btn btn-sm btn-outline-danger">Cancel run</button>
                </form>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
</div>

<div class="section-title"><h2>Scheduled runs</h2><a class="btn btn-sm btn-outline-primary" href="#add" data-open="add"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add</a></div>
<?php if ($schedules === []): ?><p class="empty empty-state">No scheduled runs yet.</p><?php endif; ?>
<?php foreach ($schedules as $s): ?>
<details class="card setup-card" <?= $oldAction === 'save' && $oldId === (int) $s['id'] ? 'open' : '' ?>>
    <summary><strong><?= $e($s['name']) ?></strong> · <?= $e(Recurrence::describe($s)) ?> · <?= $e($s['start_local']) ?> to <?= $e($s['ready_local']) ?> · <?= (int) $s['hours_back'] ?> hours back<?= $s['episode_minutes'] !== null ? ' · ' . (int) $s['episode_minutes'] . ' min' : '' ?><span class="summary-badges"><?= AdminUi::badge((int) $s['enabled'] ? 'on' : 'off') ?></span></summary>
    <form method="post" class="schedule-cancel"><?= $hidden('toggle', (int) $s['id']) ?>
        <input type="hidden" name="on" value="<?= (int) $s['enabled'] ? '0' : '1' ?>">
        <button type="submit" class="btn btn-sm btn-outline-secondary text-btn"><?= (int) $s['enabled'] ? 'Switch off' : 'Switch on' ?></button>
    </form>
    <?php include __DIR__ . '/schedule-form.php'; ?>
    <form method="post" class="schedule-cancel card-divider"><?= $hidden('delete', (int) $s['id']) ?>
        <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Delete this scheduled run</span></label>
        <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
    </form>
</details>
<?php endforeach; ?>
<details class="card setup-card add-card" id="add" <?= ($oldAction === 'save' && $oldId === 0) || $schedules === [] ? 'open' : '' ?>>
    <summary><i class="fa-solid fa-plus" aria-hidden="true"></i> <strong>Add a scheduled run</strong></summary>
    <?php $s = []; include __DIR__ . '/schedule-form.php'; ?>
</details>

<div class="setup-grid setup-grid-wide">
<section class="card setup-card" id="blackouts">
    <h2><i class="fa-solid fa-calendar-xmark" aria-hidden="true"></i> Blackout dates</h2>
    <p class="card-hint">No scheduled run starts on these dates.</p>
    <?php if ($blackouts !== []): ?>
    <ul class="plain schedule-list">
    <?php foreach ($blackouts as $b): ?>
        <li><?= $e((new DateTimeImmutable($b['local_date']))->format('D j M Y')) ?><?= $b['note'] !== '' ? ' · ' . $e($b['note']) : '' ?>
            <form method="post" class="inline"><?= $hidden('unblackout', (int) $b['id']) ?><button type="submit" class="btn btn-sm btn-outline-secondary text-btn">Remove</button></form></li>
    <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <form method="post" class="stack">
        <?= $hidden('blackout') ?>
        <div class="field-row">
            <label>From <input class="form-control" type="date" name="from" required><small class="form-text">The first day to skip.</small></label>
            <label>To <input class="form-control" type="date" name="to"><small class="form-text">Optional last day.</small></label>
        </div>
        <label>Note <input class="form-control" name="note" maxlength="120" placeholder="Holiday"><small class="form-text">An optional reminder.</small></label>
        <button class="btn btn-primary" type="submit">Add blackout</button>
    </form>
</section>
<section class="card setup-card" id="cron">
    <h2><i class="fa-solid fa-terminal" aria-hidden="true"></i> Cron job</h2>
    <p class="card-hint">The server job that starts scheduled runs on time.</p>
    <p class="alert <?= $heartbeat['ok'] ? 'alert-success ok-text' : 'alert-danger bad-text' ?>"><?= $e($heartbeat['detail']) ?></p>
    <?php if ($collection !== null): ?><p class="muted-admin">Feeds last collected <?= $e(ScheduleService::local($collection['at'])) ?> UK time<?= isset($collection['saved']) ? ': ' . (int) $collection['saved'] . ' new articles from ' . (int) $collection['sources'] . ' feeds' : '' ?>.</p><?php endif; ?>
    <p>In hPanel, add a custom cron job that runs every minute with this command:</p>
    <pre class="setup-code"><?= $e($cron) ?></pre>
    <p class="muted-admin">Cron runs on UTC. The app works out UK times itself.</p>
</section>
</div>
