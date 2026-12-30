<?php
use MorningBrief\Domain\Schedule\Recurrence;
$fid = (int) ($s['id'] ?? 0);
$useOld = ($old['action'] ?? '') === 'save' && (int) ($old['id'] ?? 0) === $fid;
$defaultsForm = ['name' => '', 'repeat_kind' => 'weekly', 'weekdays' => 'mon,tue,wed,thu,fri', 'one_off_date' => '', 'hours_back' => '24', 'start_local' => '04:30', 'cutoff_local' => '04:30', 'ready_local' => '07:00', 'episode_minutes' => ''];
$fv = static function (string $k) use ($useOld, $old, $s, $defaultsForm): string {
    $v = $useOld ? ($old[$k] ?? '') : ($s[$k] ?? $defaultsForm[$k]);
    return is_scalar($v) ? (string) $v : '';
};
$fdays = $useOld ? (is_array($old['weekdays'] ?? null) ? $old['weekdays'] : []) : explode(',', (string) ($s['weekdays'] ?? $defaultsForm['weekdays']));
?>
<form method="post" action="<?= $e($url('/admin/schedule')) ?>" class="stack setup-wide schedule-form">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= $fid ?>">
    <div class="field-row">
    <label>Name <input class="form-control" name="name" maxlength="80" required value="<?= $e($fv('name')) ?>" placeholder="Monday catch-up"><small class="form-text">A label you will recognise in the run list.</small></label>
    <label>Repeats
        <select class="form-select" name="repeat_kind" data-repeat>
            <option value="weekly" <?= $fv('repeat_kind') !== 'once' ? 'selected' : '' ?>>On chosen weekdays</option>
            <option value="once" <?= $fv('repeat_kind') === 'once' ? 'selected' : '' ?>>Once, on a date</option>
        </select>
    <small class="form-text">Repeat each week or run a single time.</small></label>
    </div>
    <fieldset class="topic-picker weekday-picker" data-when="weekly">
        <legend>Weekdays</legend>
        <p class="form-text">Choose one or more days.</p>
        <?php foreach (Recurrence::DAYS as $d => $label): ?>
            <label class="check"><input class="form-check-input" type="checkbox" name="weekdays[]" value="<?= $d ?>" <?= in_array($d, $fdays, true) ? 'checked' : '' ?>> <span><?= $e($label) ?></span></label>
        <?php endforeach; ?>
    </fieldset>
    <label data-when="once">Date <input class="form-control" type="date" name="one_off_date" value="<?= $e($fv('one_off_date')) ?>"><small class="form-text">The day this one-off run happens.</small></label>
    <div class="field-row">
        <label>Start <input class="form-control" type="time" name="start_local" required value="<?= $e($fv('start_local')) ?>"><small class="form-text">When production begins.</small></label>
        <label>Cutoff <input class="form-control" type="time" name="cutoff_local" required value="<?= $e($fv('cutoff_local')) ?>"><small class="form-text">The latest news to include.</small></label>
        <label>Ready by <input class="form-control" type="time" name="ready_local" required value="<?= $e($fv('ready_local')) ?>"><small class="form-text">When the episode should be done.</small></label>
    </div>
    <div class="field-row">
        <label>Hours back <input class="form-control" type="number" name="hours_back" min="1" max="168" required value="<?= $e($fv('hours_back')) ?>"><small class="form-text">How far back to look for stories.</small></label>
        <label>Episode length in minutes <input class="form-control" type="number" name="episode_minutes" min="3" max="40" value="<?= $e($fv('episode_minutes')) ?>" placeholder="Default <?= (int) $target_minutes ?>"><small class="form-text">Leave empty for the programme default.</small></label>
    </div>
    <p class="muted-admin">Times are UK time. The run looks for stories published in the hours before its cutoff. Leave the length empty to use the programme default.</p>
    <button class="btn btn-primary" type="submit"><?= $fid > 0 ? 'Save scheduled run' : 'Add scheduled run' ?></button>
</form>
