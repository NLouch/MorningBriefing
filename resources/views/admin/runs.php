<?php use MorningBrief\Http\AdminUi; ?>
<?php $head = ['play', 'Runs', 'Start a production run and look back at earlier ones.']; include __DIR__ . '/page-header.php'; ?>
<?php if (!empty($created_notice)): ?>
    <p class="alert alert-info notice-admin" role="status"><?= $e($created_notice) ?></p>
<?php endif; ?>
<?php if (!empty($live_error)): ?><p class="alert alert-danger error" role="alert"><?= $e($live_error) ?></p><?php endif; ?>
<section class="card panel live-start action-card">
    <div>
        <h2><?= AdminUi::icon('tower-broadcast') ?> Live-feed run</h2>
        <p class="muted-admin mb-0">Fetch your real enabled feeds (<?= (int) ($live_feed_count ?? 0) ?> enabled) and see which stories selection picks. The run stops after selection and makes no paid calls. You can then choose paid research, scripting and review audio from the run inspector. Started before the day's cutoff, it covers news up to now; afterwards it uses the scheduled cutoff.</p>
    </div>
    <div class="page-actions">
        <form method="post" action="<?= $e($url('/admin/runs/live')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button class="btn btn-primary" type="submit"><?= AdminUi::icon('play') ?> Start live-feed run</button>
        </form>
        <form method="post" action="<?= $e($url('/admin/worker')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" class="btn btn-outline-secondary text-btn"><?= AdminUi::icon('gears') ?> Run worker now</button>
        </form>
    </div>
</section>
<?php if ($runs === []): ?>
    <p class="empty empty-state">No runs yet.</p>
<?php else: ?>
<section class="card setup-card table-card">
<h2>Run history</h2>
<table class="table table-hover align-middle data" data-table>
    <thead><tr><th>Date</th><th>State</th><th data-priority="20000">Created</th><th data-priority="30000">Edition</th><th>Stage</th><th>Mode</th><th>News</th></tr></thead>
    <tbody>
    <?php foreach ($runs as $run): ?>
        <tr>
            <td class="text-nowrap"><a class="fw-semibold" href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>"><?= $e($run['local_date']) ?></a></td>
            <td><?= AdminUi::badge((string) $run['state']) ?></td>
            <td class="text-nowrap"><?= $e(substr((string) $run['created_at'], 11, 5)) ?> UTC</td>
            <td><?= $e($run['edition_type']) ?></td>
            <td><?= $e($run['current_stage'] ?? '') ?></td>
            <td><?= $e($run['mode']) ?></td>
            <td><?= $e(\MorningBrief\Domain\Pipeline\FeedMode::label($run['feed_mode'] ?? null)) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</section>
<?php endif; ?>
