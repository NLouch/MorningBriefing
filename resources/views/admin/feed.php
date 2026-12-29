<h1>Feed</h1>
<?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if (!empty($notice)): ?><p class="ok-text" role="status"><?= $e($notice) ?></p><?php endif; ?>
<?php if (!empty($issued['token'])): ?>
<section class="setup-card">
    <h2>Your private feed URL</h2>
    <p class="notice-admin">Copy this URL now. It will not be shown again. Anyone with it can listen.</p>
    <label>Feed URL <input readonly id="feed-url" value="<?= $e($issued['url']) ?>"></label>
    <p><button type="button" data-copy="#feed-url">Copy URL</button></p>
</section>
<?php endif; ?>
<section class="setup-card">
    <h2>Private podcast feed</h2>
    <?php if ($token): ?>
        <p class="ok-text">A feed URL is active.</p>
        <p class="muted-admin">Issued <?= $e(substr((string) $token['issued_at'], 0, 16)) ?> UTC. The URL itself is not stored, so it cannot be shown again.</p>
        <form method="post" class="stack">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <label class="check"><input type="checkbox" name="confirm" value="1" required> <span>Stop the current feed URL working</span></label>
            <div class="page-actions">
                <button type="submit" name="action" value="issue">Replace feed URL</button>
                <button type="submit" name="action" value="revoke" class="text-btn">Revoke feed URL</button>
            </div>
        </form>
    <?php else: ?>
        <p>No feed URL is active.</p>
        <form method="post">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button type="submit" name="action" value="issue">Create feed URL</button>
        </form>
    <?php endif; ?>
</section>
<section class="setup-card">
    <h2>Check the feed</h2>
    <?php if ($test !== null): ?>
        <?php if ($test['problems'] === []): ?><p class="ok-text" role="status">The feed looks valid with <?= (int) $test['items'] ?> published episode<?= $test['items'] === 1 ? '' : 's' ?>.</p>
        <?php else: ?><div role="alert"><p class="bad-text">The feed has problems:</p><ul><?php foreach ($test['problems'] as $p): ?><li><?= $e($p) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php endif; ?>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button type="submit" name="action" value="test" class="text-btn">Test feed</button>
    </form>
</section>
