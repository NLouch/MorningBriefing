<h1>Feed setup</h1>
<section class="hero">
    <?php if ($latest): ?><img class="cover" src="<?= $e($url('/episodes/' . $latest['public_id'] . '/media/cover-600')) ?>" width="600" height="600" alt=""><?php endif; ?>
    <div class="hero-body">
        <h2><?= $e($programme['name'] ?? 'The Morning Brief') ?></h2>
        <?php if ($latest): ?><p class="muted">Latest episode: <?= $e($latest['title']) ?></p><?php endif; ?>
        <p>The private podcast URL is a bearer secret. Anyone with the link can listen until it is rotated.</p>
        <?php if ($token): ?>
            <p>A feed token is active. The original URL is shown only once, in the newsroom, at issue or rotation.</p>
            <p class="muted">Issued <?= $e(substr((string) $token['issued_at'], 0, 16)) ?> UTC</p>
        <?php else: ?>
            <p>No feed token has been issued yet. Create one in the newsroom feed screen.</p>
        <?php endif; ?>
        <p><a class="button" href="<?= $e($url('/admin/feed')) ?>">Open feed controls</a></p>
    </div>
</section>
<section class="card">
    <h2>Listen in Apple Podcasts</h2>
    <ol>
        <li>Create the feed URL in the newsroom and copy it.</li>
        <li>On iPhone, open Podcasts, go to Library, tap the ••• menu and choose Follow a Show by URL.</li>
        <li>On a Mac, choose File, then Follow a Show by URL.</li>
        <li>Paste the URL and follow the show.</li>
    </ol>
    <p class="muted">If you replace the URL, subscribe again with the new one. Each podcast app decides when it checks for new episodes.</p>
</section>
