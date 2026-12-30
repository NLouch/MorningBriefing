<?php if (!empty($automatic)):
    $ar = $automatic; ?>
<section class="card setup-card" id="automatic">
    <h2>Scheduled run: <?= $e($ar['name']) ?></h2>
    <p><?= \MorningBrief\Http\AdminUi::badge((string) $ar['state'], \MorningBrief\Application\AutomationService::LABELS[$ar['state']] ?? (string) $ar['state']) ?><?= $ar['state'] === 'active' ? ' · ' . $e(\MorningBrief\Application\AutomationService::STAGES[$ar['stage']] ?? $ar['stage']) : '' ?><?= (int) $ar['late'] ? ' ' . \MorningBrief\Http\AdminUi::badge('late') : '' ?></p>
    <p class="muted-admin">Started <?= $e(\MorningBrief\Application\ScheduleService::local($ar['start_at'])) ?> · ready by <?= $e(\MorningBrief\Application\ScheduleService::local($ar['ready_at'], 'H:i')) ?> UK time · <?= (int) $ar['hours_back'] ?> <?= (int) $ar['hours_back'] === 1 ? 'hour' : 'hours' ?> back<?= $ar['episode_minutes'] !== null ? ' · ' . (int) $ar['episode_minutes'] . '-minute episode' : '' ?></p>
    <?php if (!empty($ar['summary'])): ?><p><?= $e($ar['summary']) ?></p><?php endif; ?>
    <?php if ($ar['state'] === 'active'): ?>
        <form method="post" action="<?= $e($url('/admin/schedule')) ?>" class="schedule-cancel">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="action" value="cancel">
            <input type="hidden" name="id" value="<?= (int) $ar['id'] ?>">
            <input type="hidden" name="back" value="<?= $e($run['public_id']) ?>">
            <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Stop this run</span></label>
            <button type="submit" class="btn btn-sm btn-outline-danger">Cancel run</button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>
