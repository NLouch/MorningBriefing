<?php $f = static fn (string $k): string => is_string($filters[$k] ?? null) ? $filters[$k] : ''; ?>
<h1>Archive</h1>
<form class="filters" method="get" action="<?= $e($url('/episodes')) ?>">
    <label>Search <input name="q" value="<?= $e($f('q')) ?>"></label>
    <label>From <input type="date" name="from" value="<?= $e($f('from')) ?>"></label>
    <label>To <input type="date" name="to" value="<?= $e($f('to')) ?>"></label>
    <label>Listening
        <select name="played">
            <option value="">All</option>
            <option value="unplayed" <?= $f('played') === 'unplayed' ? 'selected' : '' ?>>Not played</option>
            <option value="played" <?= $f('played') === 'played' ? 'selected' : '' ?>>Played</option>
        </select>
    </label>
    <label>Order
        <select name="sort">
            <option value="">Newest first</option>
            <option value="oldest" <?= $f('sort') === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
        </select>
    </label>
    <button type="submit">Filter</button>
    <?php if (array_filter($filters) !== []): ?><a href="<?= $e($url('/episodes')) ?>">Clear filters</a><?php endif; ?>
</form>
<?php if ($episodes === []): ?>
    <p class="empty">No published episodes match these filters.</p>
<?php else: ?>
    <ul class="archive-grid">
        <?php foreach ($episodes as $item) { include __DIR__ . '/card.php'; } ?>
    </ul>
<?php endif; ?>
