<h1>Providers</h1>
<p>Secrets are never shown. Model IDs stay empty until setup. Fixture adapters are used when keys are absent.</p>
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
