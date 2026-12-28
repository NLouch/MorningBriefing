<h1>Archive</h1>
<form class="filters" method="get" action="<?= $e($url('/episodes')) ?>">
    <label>Search <input name="q" value="<?= $e($filters['q'] ?? '') ?>"></label>
    <button type="submit">Filter</button>
    <?php if (!empty($filters['q'])): ?><a href="<?= $e($url('/episodes')) ?>">Clear filters</a><?php endif; ?>
</form>
<?php if ($episodes === []): ?>
    <p class="empty">No published episodes match these filters.</p>
<?php else: ?>
    <ul class="archive-grid">
        <?php foreach ($episodes as $episode): ?>
            <li class="card">
                <a href="<?= $e($url('/episodes/' . $episode['public_id'])) ?>">
                    <strong><?= $e($episode['title']) ?></strong>
                    <span><?= $e($episode['published_at'] ?? '') ?></span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
