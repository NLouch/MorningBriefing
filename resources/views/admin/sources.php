<h1>Sources</h1>
<p>No feed is enabled by default. Add an authorised RSS or Atom URL. Preview does not store articles or enable the source.</p>
<?php if (!empty($fixture)): ?>
    <p class="notice-admin">Fixture mode reads labelled synthetic feeds named after the source host. Live publisher hosts are not called.</p>
<?php endif; ?>
<?php if (($error ?? '') === 'duplicate'): ?>
    <p class="error">That feed URL is already stored.</p>
<?php elseif (($error ?? '') === 'invalid'): ?>
    <p class="error">That URL was rejected. Use a public HTTP(S) feed address.</p>
<?php elseif (!empty($error)): ?>
    <p class="error"><?= $e($error) ?></p>
<?php endif; ?>
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label>Feed URL <input name="url" type="url" required></label>
    <button type="submit">Add source</button>
</form>
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label>Preview URL <input name="preview_url" type="url" required></label>
    <button type="submit" class="text-btn">Preview feed</button>
</form>
<?php if (!empty($preview) && !empty($preview['ok'])): ?>
    <section class="panel">
        <h2>Preview</h2>
        <?php if (!empty($preview['fixture'])): ?><p>These items are synthetic fixture material, not news.</p><?php endif; ?>
        <?php if (($preview['items'] ?? []) === []): ?>
            <p class="empty">The feed returned no items.</p>
        <?php else: ?>
            <ul class="plain">
                <?php foreach ($preview['items'] as $item): ?>
                    <li><?= $e($item['title'] ?? '') ?> · <?= $e($item['url'] ?? '') ?><?php if (!empty($item['published_at'])): ?> · <?= $e(substr((string) $item['published_at'], 0, 16)) ?><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php if ($sources === []): ?>
    <p class="empty">No sources yet.</p>
<?php else: ?>
    <table class="data">
        <thead><tr><th>Feed</th><th>Health</th><th>Last fetch</th><th>State</th></tr></thead>
        <tbody>
        <?php foreach ($sources as $source): ?>
            <tr>
                <td><?= $e($source['normalized_url']) ?></td>
                <td><?= $e($source['health']) ?></td>
                <td><?= $e($source['last_fetch_at'] ?? 'Never') ?></td>
                <td>
                    <?= (int) $source['enabled'] ? 'enabled' : 'disabled' ?>
                    <form method="post" class="inline">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="toggle_id" value="<?= (int) $source['id'] ?>">
                        <button type="submit">Toggle</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
