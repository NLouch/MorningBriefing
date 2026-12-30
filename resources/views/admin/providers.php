<?php $head = ['cubes', 'Providers', 'An overview of the outside services the programme relies on.']; include __DIR__ . '/page-header.php'; ?>
<p class="alert alert-info info-note">Secrets are never shown. Use <a href="<?= $e($url('/admin/setup')) ?>">Provider setup</a> to add credentials, choose models and test connections.</p>
<?php include __DIR__ . '/setup-status.php'; ?>
<section class="card setup-card table-card">
<h2><i class="fa-solid fa-diagram-project" aria-hidden="true"></i> Adapters in use</h2>
<p class="muted-admin">These are the adapters the pipeline uses now. In fixture mode they stay unpaid fixtures. Confirmed live drafts and review audio on live-feed runs use the saved OpenAI and ElevenLabs setup.</p>
<table class="table table-hover align-middle data" data-table>
    <thead><tr><th>Kind</th><th>Adapter</th><th>Credentials</th><th>Notes</th></tr></thead>
    <tbody>
    <?php foreach ($adapters as $kind => $adapter): ?>
        <tr>
            <td><?= $e($kind) ?></td>
            <td><?= $e($adapter['identity']) ?></td>
            <td><?= !empty($adapter['fixture']) ? \MorningBrief\Http\AdminUi::badge('fixture', 'fixture', 'warning') : ($adapter['credentials_present'] ? \MorningBrief\Http\AdminUi::badge('ok', 'present') : \MorningBrief\Http\AdminUi::badge('absent', 'absent', 'secondary')) ?></td>
            <td><?= $e(implode(' ', $adapter['errors'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<p class="muted-admin mb-0">Audio assembly remains unverified. No paid job has been run.</p>
</section>
