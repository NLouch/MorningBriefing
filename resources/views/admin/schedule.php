<h1>Schedule</h1>
<?php if (!empty($error)): ?><p class="error"><?= $e($error) ?></p><?php endif; ?>
<?php if ($schedule): ?>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <p>Timezone <?= $e($schedule['timezone']) ?>. Hostinger cron is UTC. Edition times are evaluated in Europe/London.</p>
        <label>Start <input name="start_local" value="<?= $e($schedule['start_local']) ?>" required></label>
        <label>Cutoff <input name="cutoff_local" value="<?= $e($schedule['cutoff_local']) ?>" required></label>
        <label>Ready by <input name="target_local" value="<?= $e($schedule['target_local']) ?>" required></label>
        <label>Late policy
            <select name="late_policy">
                <option value="publish_late_labelled" <?= $schedule['late_policy'] === 'publish_late_labelled' ? 'selected' : '' ?>>Publish late and label it</option>
                <option value="hold" <?= $schedule['late_policy'] === 'hold' ? 'selected' : '' ?>>Hold</option>
            </select>
        </label>
        <label><input type="checkbox" name="paused" value="1" <?= !empty($paused) ? 'checked' : '' ?>> Pause automatic runs</label>
        <button type="submit">Save schedule</button>
    </form>
<?php endif; ?>
