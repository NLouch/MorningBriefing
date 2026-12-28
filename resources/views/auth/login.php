<main class="auth-card">
    <p class="kicker">niklouch.com</p>
    <h1>The Morning Brief</h1>
    <p class="lede">Private listening for the daily programme. Sign in to continue.</p>
    <?php if (!empty($setup)): ?>
        <p class="notice">No owner account exists yet. Create one on the server with <code>php bin/setup-owner.php</code>. There is no default password.</p>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <p class="error" role="alert"><?= $e($error) ?></p>
    <?php endif; ?>
    <form method="post" action="<?= $e($url('/login')) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="next" value="<?= $e($next ?? '/') ?>">
        <label>Username <input name="username" autocomplete="username" required></label>
        <label>Password <input type="password" name="password" autocomplete="current-password" required></label>
        <button type="submit">Sign in</button>
    </form>
</main>
