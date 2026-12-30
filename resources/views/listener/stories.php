<header class="page-intro">
    <p class="kicker"><i class="fa-solid fa-newspaper" aria-hidden="true"></i> Covered so far</p>
    <h1>Story history</h1>
    <p class="lede">The stories your programme has covered, with their sources.</p>
</header>
<form class="filters" method="get" action="<?= $e($url('/stories')) ?>" role="search">
    <div class="search-row">
        <label class="search-field"><span class="visually-hidden">Search</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input class="form-control form-control-lg" type="search" name="q" value="<?= $e($q ?? '') ?>" placeholder="Search stories"></label>
        <button class="btn btn-primary btn-lg" type="submit">Search</button>
    </div>
    <?php if (($q ?? '') !== ''): ?><a class="clear-link" href="<?= $e($url('/stories')) ?>"><i class="fa-solid fa-xmark" aria-hidden="true"></i> Clear</a><?php endif; ?>
</form>
<?php if ($stories === []): ?>
    <div class="empty empty-state"><i class="fa-regular fa-newspaper" aria-hidden="true"></i><p><?= ($q ?? '') !== '' ? 'No published stories match that search.' : 'Published story history will appear after the first edition.' ?></p></div>
<?php else: ?>
    <ol class="story-grid">
        <?php foreach ($stories as $story): $sources = json_decode((string) ($story['source_snapshot_json'] ?? ''), true) ?: []; ?>
            <li class="story-card">
                <p class="kicker"><?= $e((new DateTimeImmutable((string) $story['published_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/London'))->format('j M Y')) ?></p>
                <h2><?= $e($story['title_snapshot'] ?: $story['canonical_title']) ?></h2>
                <p><?= $e($story['summary_snapshot'] ?? '') ?></p>
                <p class="small heard-in"><i class="fa-solid fa-headphones" aria-hidden="true"></i> Heard in <a href="<?= $e($url('/episodes/' . $story['episode_public_id'])) ?>"><?= $e($story['episode_title']) ?></a></p>
                <?php if ($sources !== []): ?>
                <ul class="sources small">
                    <?php foreach ($sources as $src): ?><li><a href="<?= $e($src['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($src['publisher']) ?>: <?= $e($src['title']) ?></a></li><?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>
