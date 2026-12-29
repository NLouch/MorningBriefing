<div class="setup-grid">
<?php foreach ($overview as $role => $o): ?>
    <section class="setup-card" id="status-<?= $e($role) ?>">
        <h3><?= $e($o['label']) ?></h3>
        <p class="<?= $o['missing'] === [] ? 'ok-text' : 'bad-text' ?>"><?= $o['missing'] === [] ? 'Configured' : count($o['missing']) . ' missing' ?></p>
        <ul class="setup-list">
            <?php foreach ($o['credentials'] as $c): ?>
                <li><?= $e($c['label']) ?>: <?= match ($c['source']) { 'config' => 'in server configuration', 'stored' => 'saved', 'unreadable' => 'unreadable', default => 'not set' } ?></li>
            <?php endforeach; ?>
            <?php if ($o['has_model']): ?><li>Model: <?= $o['model'] !== '' ? '<code>' . $e($o['model']) . '</code>' : 'not set' ?></li><?php endif; ?>
            <?php if (\MorningBrief\Domain\Setup\Providers::ROLES[$role]['paid']): ?>
                <li>Estimate: <?= $o['price'] ? '£' . $e(\MorningBrief\Domain\Budget\Money::exactGbp((int) $o['price']['estimate_micros'])) . ' per call' : 'not set' ?></li>
            <?php endif; ?>
            <?php if ($role === 'weather'): ?><li>Cost: free plan, up to 360 calls per day</li><?php endif; ?>
            <?php if ($o['check'] !== []): ?><li>Last test: <?= $e((string) ($o['check']['message'] ?? '')) ?></li><?php endif; ?>
        </ul>
        <?php if ($o['missing'] !== []): ?>
            <p class="muted-admin">Still missing: <?= $e(implode(', ', $o['missing'])) ?></p>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>
