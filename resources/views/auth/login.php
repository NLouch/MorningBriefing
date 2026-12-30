<main class="auth-shell">
    <section class="auth-intro">
        <img class="auth-mark" src="<?= $e($url('/assets/icons/icon-192.png')) ?>" width="64" height="64" alt="">
        <p class="kicker">niklouch.com</p>
        <h1>The Morning Brief</h1>
        <p class="lede">Private listening for the daily programme. Sign in to continue.</p>
        <ul class="auth-points d-none d-lg-grid">
            <li><i class="fa-solid fa-headphones" aria-hidden="true"></i> A fresh programme from the sources you choose</li>
            <li><i class="fa-solid fa-list-ul" aria-hidden="true"></i> Chapters, transcripts and sources for every story</li>
            <li><i class="fa-solid fa-lock" aria-hidden="true"></i> Private to you</li>
        </ul>
    </section>
    <section class="auth-card">
        <h2>Sign in</h2>
        <?php if (!empty($setup)): ?>
            <p class="alert alert-warning notice">No owner account exists yet. Create one on the server with <code>php bin/setup-owner.php</code>. There is no default password.</p>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
            <p class="alert alert-danger error" role="alert"><?= $e($error) ?></p>
        <?php endif; ?>
        <form method="post" action="<?= $e($url('/login')) ?>" class="vstack gap-3">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="next" value="<?= $e($next ?? '/') ?>">
            <div>
                <label class="form-label" for="username">Username</label>
                <div class="input-group input-group-lg"><span class="input-group-text"><i class="fa-solid fa-user" aria-hidden="true"></i></span><input class="form-control" id="username" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" required></div>
            </div>
            <div>
                <label class="form-label" for="password">Password</label>
                <div class="input-group input-group-lg"><span class="input-group-text"><i class="fa-solid fa-lock" aria-hidden="true"></i></span><input class="form-control" id="password" type="password" name="password" autocomplete="current-password" required></div>
            </div>
            <button class="btn btn-primary btn-lg" type="submit">Sign in</button>
        </form>
    </section>
</main>
