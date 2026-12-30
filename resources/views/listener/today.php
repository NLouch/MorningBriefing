<?php
use MorningBrief\Domain\Package\EpisodePackage;
$local = new DateTimeImmutable('now', new DateTimeZone('Europe/London'));
$day = static fn (string $d): string => (new DateTimeImmutable($d))->format('l j F Y');
?>
<header class="today-intro">
    <p class="kicker"><i class="fa-solid fa-sun" aria-hidden="true"></i> <?= $e(strtoupper($local->format('l j F'))) ?> · Daily edition</p>
    <h1>Your morning, in focus.</h1>
</header>
<?php if (empty($featured)): ?>
    <section class="hero-card">
        <span class="hero-card-icon"><i class="fa-solid fa-headphones" aria-hidden="true"></i></span>
        <p class="lede">The first edition is not published yet. When a validated programme is ready, it will appear here.</p>
        <?php if ($run && in_array($run['state'], ['queued', 'running', 'waiting_retry', 'validating'], true)): ?>
            <p class="status">Today’s edition is being prepared.</p>
        <?php elseif ($run && in_array($run['state'], ['failed', 'cancelled'], true)): ?>
            <p class="status">Today’s edition is not available. The previous published programme remains the latest if one exists.</p>
        <?php else: ?>
            <p class="status">No published edition is available yet.</p>
        <?php endif; ?>
        <p class="page-actions"><a class="btn btn-primary" href="<?= $e($url('/feed')) ?>">Feed setup</a> <a class="btn btn-ghost" href="<?= $e($url('/admin')) ?>">Open newsroom</a></p>
    </section>
<?php else: $pk = $featured['package']; $link = $url('/episodes/' . $featured['public_id']); ?>
    <?php if ($pk['local_date'] < $local->format('Y-m-d') && $run && in_array($run['state'], ['queued', 'running', 'waiting_retry', 'validating'], true)): ?>
        <p class="status"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i> Today’s edition is being prepared. Here is the latest published edition.</p>
    <?php endif; ?>
    <section class="hero">
        <img class="hero-backdrop" src="<?= $e($link . '/media/cover-600') ?>" alt="" aria-hidden="true">
        <div class="hero-cover"><img class="cover" src="<?= $e($link . '/media/cover-600') ?>" width="600" height="600" alt="Cover art for <?= $e($featured['title']) ?>"></div>
        <div class="hero-body">
            <p class="kicker"><?= $e($day($pk['local_date'])) ?></p>
            <h2><?= $e($featured['title']) ?></h2>
            <p class="hero-summary"><?= $e($featured['summary'] ?? '') ?></p>
            <p class="meta-chips"><span><i class="fa-regular fa-clock" aria-hidden="true"></i> <?= max(1, (int) round($pk['duration_ms'] / 60000)) ?> min</span><span><i class="fa-solid fa-list-ul" aria-hidden="true"></i> <?= count($pk['chapters']) ?> chapters</span></p>
            <p class="page-actions">
                <button type="button" class="btn btn-primary btn-lg" data-play-episode><?= $progress !== null && empty($progress['completed']) && (int) $progress['position_ms'] > 0 ? 'Continue listening' : 'Play episode' ?></button>
                <a class="btn btn-ghost btn-lg" href="<?= $e($link . '#chapters') ?>"><i class="fa-solid fa-list-ul" aria-hidden="true"></i> Chapters</a>
                <a class="btn btn-ghost btn-lg" href="<?= $e($link . '/transcript') ?>"><i class="fa-solid fa-align-left" aria-hidden="true"></i> Transcript</a>
            </p>
            <?php $player_episode = $featured; include __DIR__ . '/player.php'; ?>
        </div>
    </section>
    <?php foreach ($pk['stories'] as $s): if ($s['key'] !== 'weather') { continue; } ?>
    <section class="weather-card">
        <span class="weather-icon"><i class="fa-solid fa-cloud-sun" aria-hidden="true"></i></span>
        <div>
            <h2><?= $e($s['title']) ?></h2>
            <p class="summary-short"><?= $e($s['summary']) ?></p>
            <p class="muted small"><a href="<?= $e(\MorningBrief\Infrastructure\Adapters\MetOfficeForecast::SOURCE_URL) ?>" rel="noopener noreferrer" target="_blank"><?= $e(\MorningBrief\Infrastructure\Adapters\MetOfficeForecast::ATTRIBUTION) ?></a></p>
        </div>
    </section>
    <?php endforeach; ?>
    <?php $storiesIn = array_filter($pk['stories'], static fn (array $s): bool => $s['key'] !== 'weather'); if ($storiesIn !== []): ?>
    <section>
        <div class="section-head"><h2>In this edition</h2><a href="<?= $e($link) ?>">Episode details <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></div>
        <ol class="story-grid">
        <?php foreach ($storiesIn as $s): ?>
            <li class="story-card">
                <p class="story-meta"><span class="story-time"><i class="fa-solid fa-play" aria-hidden="true"></i> <?= $e(EpisodePackage::clock($s['start_ms'])) ?></span><span><?= count($s['sources']) ?> source<?= count($s['sources']) === 1 ? '' : 's' ?></span></p>
                <h3><button type="button" class="link-btn" data-seek="<?= (int) $s['start_ms'] ?>" data-player="episode-player"><?= $e($s['title']) ?></button></h3>
                <p class="summary-short"><?= $e($s['summary']) ?></p>
            </li>
        <?php endforeach; ?>
        </ol>
    </section>
    <?php endif; ?>
<?php endif; ?>
<section>
    <div class="section-head"><h2>Recent episodes</h2><?php if ($recent !== []): ?><a href="<?= $e($url('/episodes')) ?>">See the archive <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a><?php endif; ?></div>
    <?php if ($recent === []): ?>
        <p class="muted">The archive is empty until the first validated publication.</p>
    <?php else: ?>
        <ul class="archive-grid archive-rail">
            <?php foreach ($recent as $item) { include __DIR__ . '/card.php'; } ?>
        </ul>
    <?php endif; ?>
</section>
