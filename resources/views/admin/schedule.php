<h1>Schedule</h1>
<?php if ($schedule): ?>
    <dl class="defs">
        <dt>Timezone</dt><dd><?= $e($schedule['timezone']) ?></dd>
        <dt>Start</dt><dd><?= $e($schedule['start_local']) ?></dd>
        <dt>Cutoff</dt><dd><?= $e($schedule['cutoff_local']) ?></dd>
        <dt>Ready by</dt><dd><?= $e($schedule['target_local']) ?></dd>
        <dt>Late policy</dt><dd><?= $e($schedule['late_policy']) ?></dd>
    </dl>
    <p>Hostinger cron is UTC. Edition times are evaluated in Europe/London.</p>
<?php endif; ?>
