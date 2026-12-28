<h1>Feed</h1>
<p>Issue or rotate the private token. The plaintext URL is shown once.</p>
<form method="post">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <button type="submit">Issue or rotate token</button>
</form>
<?php if (!empty($issued['token'])): ?>
    <p class="notice">Copy this URL now. It will not be shown again.</p>
    <p><code><?= $e($url('/podcast/' . $issued['token'] . '/feed.xml')) ?></code></p>
<?php elseif ($token): ?>
    <p>A token is active. Rotate it to get a new URL.</p>
<?php else: ?>
    <p>No token issued.</p>
<?php endif; ?>
