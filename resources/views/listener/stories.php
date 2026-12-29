<h1>Story history</h1>
<form class="filters" method="get" action="<?= $e($url('/stories')) ?>">
    <label>Search <input name="q" value="<?= $e($q ?? '') ?>"></label>
    <button type="submit">Search</button>
    <?php if (($q ?? '') !== ''): ?><a href="<?= $e($url('/stories')) ?>">Clear</a><?php endif; ?>
</form>
<?php if ($stories === []): ?>
    <p class="empty"><?= ($q ?? '') !== '' ? 'No published stories match that search.' : 'Published story history will appear after the first edition.' ?></p>
<?php else: ?>
    <ol class="card-list">
        <?php foreach ($stories as $story): $sources = json_decode((string) ($story['source_snapshot_json'] ?? ''), true) ?: []; ?>
            <li class="card story-card">
                <p class="kicker"><?= $e((new DateTimeImmutable((string) $story['published_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/London'))->format('j M Y')) ?></p>
                <h2><?= $e($story['title_snapshot'] ?: $story['canonical_title']) ?></h2>
                <p><?= $e($story['summary_snapshot'] ?? '') ?></p>
                <p class="small">Heard in <a href="<?= $e($url('/episodes/' . $story['episode_public_id'])) ?>"><?= $e($story['episode_title']) ?></a></p>
                <?php if ($sources !== []): ?>
                <ul class="sources small">
                    <?php foreach ($sources as $src): ?><li><a href="<?= $e($src['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($src['publisher']) ?>: <?= $e($src['title']) ?></a></li><?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>
