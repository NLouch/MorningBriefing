<h1>Feed setup</h1>
<p>The private podcast URL is a bearer secret. Anyone with the link can listen until it is rotated.</p>
<?php if ($token): ?>
    <p>A feed token is active. The original URL is shown only once, in the newsroom, at issue or rotation.</p>
    <p class="muted">Issued <?= $e($token['issued_at']) ?></p>
<?php else: ?>
    <p>No feed token has been issued yet. Create one in the newsroom feed screen.</p>
<?php endif; ?>
<p>Add the show by URL in a compatible podcast app. Apple refresh timing is outside this site’s control.</p>
<p><a href="<?= $e($url('/admin/feed')) ?>">Open feed controls</a></p>
