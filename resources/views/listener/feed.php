<header class="page-intro">
    <p class="kicker"><i class="fa-solid fa-rss" aria-hidden="true"></i> Podcast apps</p>
    <h1>Feed setup</h1>
    <p class="lede">Follow the programme in your favourite podcast app.</p>
</header>
<section class="hero hero-compact">
    <div class="hero-cover"><?php if ($latest): ?><img class="cover" src="<?= $e($url('/episodes/' . $latest['public_id'] . '/media/cover-600')) ?>" width="600" height="600" alt=""><?php else: ?><img class="cover" src="<?= $e($url('/assets/icons/icon-512.png')) ?>" width="512" height="512" alt=""><?php endif; ?></div>
    <div class="hero-body">
        <h2><?= $e($programme['name'] ?? 'The Morning Brief') ?></h2>
        <?php if ($latest): ?><p class="muted">Latest episode: <?= $e($latest['title']) ?></p><?php endif; ?>
        <p><i class="fa-solid fa-key" aria-hidden="true"></i> The private podcast URL is a bearer secret. Anyone with the link can listen until it is rotated.</p>
        <?php if ($token): ?>
            <p><span class="badge rounded-pill played-badge"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Feed active</span></p>
            <p>A feed token is active. The original URL is shown only once, in the newsroom, at issue or rotation.</p>
            <p class="muted">Issued <?= $e(substr((string) $token['issued_at'], 0, 16)) ?> UTC</p>
        <?php else: ?>
            <p>No feed token has been issued yet. Create one in the newsroom feed screen.</p>
        <?php endif; ?>
        <p><a class="btn btn-primary btn-lg" href="<?= $e($url('/admin/feed')) ?>"><i class="fa-solid fa-sliders" aria-hidden="true"></i> Open feed controls</a></p>
    </div>
</section>
<section class="surface">
    <h2><i class="fa-solid fa-podcast" aria-hidden="true"></i> Listen in Apple Podcasts</h2>
    <ol class="steps">
        <li>Create the feed URL in the newsroom and copy it.</li>
        <li>On iPhone, open Podcasts, go to Library, tap the ••• menu and choose Follow a Show by URL.</li>
        <li>On a Mac, choose File, then Follow a Show by URL.</li>
        <li>Paste the URL and follow the show.</li>
    </ol>
    <p class="muted">If you replace the URL, subscribe again with the new one. Each podcast app decides when it checks for new episodes.</p>
</section>
