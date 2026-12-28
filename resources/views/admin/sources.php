<h1>Sources</h1>
<p>No feed is enabled by default. Add an authorised RSS or Atom URL.</p>
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label>Feed URL <input name="url" type="url" required></label>
    <button type="submit">Add source</button>
</form>
<?php if ($sources === []): ?>
    <p class="empty">No sources yet.</p>
<?php else: ?>
    <ul class="plain">
    <?php foreach ($sources as $source): ?>
        <li>
            <?= $e($source['normalized_url']) ?> · <?= (int) $source['enabled'] ? 'enabled' : 'disabled' ?>
            <form method="post" class="inline">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="toggle_id" value="<?= (int) $source['id'] ?>">
                <button type="submit">Toggle</button>
            </form>
        </li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
