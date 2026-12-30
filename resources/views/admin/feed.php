<?php $head = ['rss', 'Feed', 'Control the private podcast URL used by podcast apps.']; include __DIR__ . '/page-header.php'; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if (!empty($notice)): ?><p class="alert alert-success ok-text" role="status" data-toast><?= $e($notice) ?></p><?php endif; ?>
<?php if (!empty($issued['token'])): ?>
<section class="card setup-card">
    <h2>Your private feed URL</h2>
    <p class="alert alert-warning notice-admin">Copy this URL now. It will not be shown again. Anyone with it can listen.</p>
    <label>Feed URL <input class="form-control" readonly id="feed-url" value="<?= $e($issued['url']) ?>"></label>
    <p><button class="btn btn-primary" type="button" data-copy="#feed-url">Copy URL</button></p>
</section>
<?php endif; ?>
<div class="setup-grid setup-grid-wide">
<section class="card setup-card">
    <h2><i class="fa-solid fa-rss" aria-hidden="true"></i> Private podcast feed</h2>
    <p class="card-hint">Paste this URL into a podcast app to follow new episodes automatically.</p>
    <?php if ($token): ?>
        <p class="ok-text">A feed URL is active.</p>
        <p class="muted-admin">Issued <?= $e(substr((string) $token['issued_at'], 0, 16)) ?> UTC. The URL itself is not stored, so it cannot be shown again.</p>
        <form method="post" class="stack">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Stop the current feed URL working</span></label>
            <div class="page-actions">
                <button class="btn btn-primary" type="submit" name="action" value="issue">Replace feed URL</button>
                <button type="submit" name="action" value="revoke" class="btn btn-outline-danger">Revoke feed URL</button>
            </div>
        </form>
    <?php else: ?>
        <p>No feed URL is active.</p>
        <form method="post">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button class="btn btn-primary" type="submit" name="action" value="issue">Create feed URL</button>
        </form>
    <?php endif; ?>
</section>
<section class="card setup-card">
    <h2><i class="fa-solid fa-stethoscope" aria-hidden="true"></i> Check the feed</h2>
    <p class="card-hint">Builds the feed and checks that podcast apps can read it.</p>
    <?php if ($test !== null): ?>
        <?php if ($test['problems'] === []): ?><p class="alert alert-success ok-text" role="status">The feed looks valid with <?= (int) $test['items'] ?> published episode<?= $test['items'] === 1 ? '' : 's' ?>.</p>
        <?php else: ?><div role="alert"><p class="bad-text">The feed has problems:</p><ul><?php foreach ($test['problems'] as $p): ?><li><?= $e($p) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php endif; ?>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button type="submit" name="action" value="test" class="btn btn-outline-secondary text-btn">Test feed</button>
    </form>
</section>
</div>
