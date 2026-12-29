<h1>Runs</h1>
<?php if (!empty($created_notice)): ?>
    <p class="notice-admin"><?= $e($created_notice) ?></p>
<?php endif; ?>
<?php if (!empty($live_error)): ?><p class="error"><?= $e($live_error) ?></p><?php endif; ?>
<section class="panel live-start">
    <h2>Live-feed run</h2>
    <p>Fetch your real enabled feeds (<?= (int) ($live_feed_count ?? 0) ?> enabled) and see which stories selection picks. The run stops after selection and makes no paid calls. You can then choose paid research, scripting and review audio from the run inspector. Started before the day's cutoff, it covers news up to now; afterwards it uses the scheduled cutoff.</p>
    <div class="page-actions">
        <form method="post" action="<?= $e($url('/admin/runs/live')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit">Start live-feed run</button>
        </form>
        <form method="post" action="<?= $e($url('/admin/worker')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" class="text-btn">Run worker now</button>
        </form>
    </div>
</section>
<?php if ($runs === []): ?>
    <p class="empty">No runs yet.</p>
<?php else: ?>
<table class="data">
    <thead><tr><th>Date</th><th>Created</th><th>Edition</th><th>State</th><th>Stage</th><th>Mode</th><th>News</th></tr></thead>
    <tbody>
    <?php foreach ($runs as $run): ?>
        <tr>
            <td><a href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>"><?= $e($run['local_date']) ?></a></td>
            <td><?= $e(substr((string) $run['created_at'], 11, 5)) ?> UTC</td>
            <td><?= $e($run['edition_type']) ?></td>
            <td><?= $e($run['state']) ?></td>
            <td><?= $e($run['current_stage'] ?? '') ?></td>
            <td><?= $e($run['mode']) ?></td>
            <td><?= $e(\MorningBrief\Domain\Pipeline\FeedMode::label($run['feed_mode'] ?? null)) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
