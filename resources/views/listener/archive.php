<?php $f = static fn (string $k): string => is_string($filters[$k] ?? null) ? $filters[$k] : ''; $active = array_filter($filters) !== []; ?>
<header class="page-intro">
    <p class="kicker"><i class="fa-solid fa-box-archive" aria-hidden="true"></i> Library</p>
    <h1>Archive</h1>
    <p class="lede">Every published edition, ready to replay.</p>
</header>
<form class="filters" method="get" action="<?= $e($url('/episodes')) ?>" role="search">
    <div class="search-row">
        <label class="search-field"><span class="visually-hidden">Search</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input class="form-control form-control-lg" type="search" name="q" value="<?= $e($f('q')) ?>" placeholder="Search episodes"></label>
        <button class="btn btn-primary btn-lg" type="submit">Filter</button>
    </div>
    <details class="filter-more" <?= $active ? 'open' : '' ?>>
        <summary><i class="fa-solid fa-sliders" aria-hidden="true"></i> More filters</summary>
        <div class="row g-3 mt-1">
            <label class="col-6 col-lg-3 form-label">From <input class="form-control" type="date" name="from" value="<?= $e($f('from')) ?>"></label>
            <label class="col-6 col-lg-3 form-label">To <input class="form-control" type="date" name="to" value="<?= $e($f('to')) ?>"></label>
            <label class="col-6 col-lg-3 form-label">Listening
                <select class="form-select" name="played">
                    <option value="">All</option>
                    <option value="unplayed" <?= $f('played') === 'unplayed' ? 'selected' : '' ?>>Not played</option>
                    <option value="played" <?= $f('played') === 'played' ? 'selected' : '' ?>>Played</option>
                </select>
            </label>
            <label class="col-6 col-lg-3 form-label">Order
                <select class="form-select" name="sort">
                    <option value="">Newest first</option>
                    <option value="oldest" <?= $f('sort') === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
                </select>
            </label>
        </div>
    </details>
    <?php if ($active): ?><a class="clear-link" href="<?= $e($url('/episodes')) ?>"><i class="fa-solid fa-xmark" aria-hidden="true"></i> Clear filters</a><?php endif; ?>
</form>
<?php if ($episodes === []): ?>
    <div class="empty empty-state"><i class="fa-solid fa-box-open" aria-hidden="true"></i><p>No published episodes match these filters.</p></div>
<?php else: ?>
    <p class="muted small mb-0"><?= count($episodes) ?> episode<?= count($episodes) === 1 ? '' : 's' ?></p>
    <ul class="archive-grid">
        <?php foreach ($episodes as $item) { include __DIR__ . '/card.php'; } ?>
    </ul>
<?php endif; ?>
