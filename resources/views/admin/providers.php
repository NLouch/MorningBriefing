<h1>Providers</h1>
<p>Secrets are never shown. Use <a href="<?= $e($url('/admin/setup')) ?>">Provider setup</a> to add credentials, choose models and test connections.</p>
<?php include __DIR__ . '/setup-status.php'; ?>
<h2>Adapters in use</h2>
<p class="muted-admin">These are the adapters the pipeline uses now. In fixture mode they stay unpaid fixtures. Confirmed live drafts and review audio on live-feed runs use the saved OpenAI and ElevenLabs setup.</p>
<table class="data">
    <thead><tr><th>Kind</th><th>Adapter</th><th>Credentials</th><th>Notes</th></tr></thead>
    <tbody>
    <?php foreach ($adapters as $kind => $adapter): ?>
        <tr>
            <td><?= $e($kind) ?></td>
            <td><?= $e($adapter['identity']) ?></td>
            <td><?= !empty($adapter['fixture']) ? 'fixture' : ($adapter['credentials_present'] ? 'present' : 'absent') ?></td>
            <td><?= $e(implode(' ', $adapter['errors'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<p>Audio assembly remains unverified. No paid job has been run.</p>
