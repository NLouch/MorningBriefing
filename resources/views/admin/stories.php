<?php use MorningBrief\Http\AdminUi; ?>
<?php $head = ['clock-rotate-left', 'Story memory', 'Stories the newsroom has seen and which of them were published.']; include __DIR__ . '/page-header.php'; ?>
<p class="alert alert-info info-note">Last reported stays empty until a successful publication. Seeing a story in a run does not mark it as covered. New candidates are compared with stories published in the last 14 days. Unchanged stories are skipped and real developments are covered as updates.</p>
<?php if ($stories === []): ?>
    <p class="empty empty-state">No stories stored yet.</p>
<?php else: $reported = count(array_filter($stories, static fn (array $s): bool => $s['last_reported_at'] !== null)); ?>
    <div class="row g-3 stat-row">
        <div class="col-6 col-lg-3"><div class="card stat-card"><span class="stat-icon tone-info"><?= AdminUi::icon('newspaper') ?></span><div><p>Stories seen</p><strong><?= count($stories) ?></strong></div></div></div>
        <div class="col-6 col-lg-3"><div class="card stat-card"><span class="stat-icon tone-success"><?= AdminUi::icon('circle-check') ?></span><div><p>Reported</p><strong><?= $reported ?></strong></div></div></div>
    </div>
    <section class="card setup-card table-card">
    <table class="table table-hover align-middle data" data-table>
        <thead><tr><th>Story</th><th>Status</th><th>Last seen</th><th>Last reported</th></tr></thead>
        <tbody>
        <?php foreach ($stories as $story): ?>
            <tr>
                <td class="cell-wide"><?= $e($story['canonical_title']) ?></td>
                <td><?= AdminUi::badge((string) $story['lifecycle_status'], null, $story['last_reported_at'] !== null ? 'success' : 'secondary') ?></td>
                <td class="text-nowrap" data-order="<?= $e((string) $story['last_seen_at']) ?>"><?= $e(AdminUi::when($story['last_seen_at'])) ?></td>
                <td class="text-nowrap" data-order="<?= $e((string) ($story['last_reported_at'] ?? '')) ?>"><?= $story['last_reported_at'] !== null ? $e(AdminUi::when($story['last_reported_at'])) : '<span class="muted-admin">Not reported</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </section>
<?php endif; ?>
