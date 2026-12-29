<?php
use MorningBrief\Domain\Package\EpisodePackage;
$local = new DateTimeImmutable('now', new DateTimeZone('Europe/London'));
$day = static fn (string $d): string => (new DateTimeImmutable($d))->format('l j F Y');
?>
<p class="kicker"><?= $e(strtoupper($local->format('l j F'))) ?> · Daily edition</p>
<h1>Your morning, in focus.</h1>
<?php if (empty($featured)): ?>
    <section class="hero-card">
        <p class="lede">The first edition is not published yet. When a validated programme is ready, it will appear here.</p>
        <?php if ($run && in_array($run['state'], ['queued', 'running', 'waiting_retry', 'validating'], true)): ?>
            <p class="status">Today’s edition is being prepared.</p>
        <?php elseif ($run && in_array($run['state'], ['failed', 'cancelled'], true)): ?>
            <p class="status">Today’s edition is not available. The previous published programme remains the latest if one exists.</p>
        <?php else: ?>
            <p class="status">No published edition is available yet.</p>
        <?php endif; ?>
        <p><a class="button" href="<?= $e($url('/feed')) ?>">Feed setup</a> <a href="<?= $e($url('/admin')) ?>">Open newsroom</a></p>
    </section>
<?php else: $pk = $featured['package']; $link = $url('/episodes/' . $featured['public_id']); ?>
    <?php if ($pk['local_date'] < $local->format('Y-m-d') && $run && in_array($run['state'], ['queued', 'running', 'waiting_retry', 'validating'], true)): ?>
        <p class="status">Today’s edition is being prepared. Here is the latest published edition.</p>
    <?php endif; ?>
    <section class="hero">
        <img class="cover" src="<?= $e($link . '/media/cover-600') ?>" width="600" height="600" alt="Cover art for <?= $e($featured['title']) ?>">
        <div class="hero-body">
            <p class="kicker"><?= $e($day($pk['local_date'])) ?></p>
            <h2><?= $e($featured['title']) ?></h2>
            <p><?= $e($featured['summary'] ?? '') ?></p>
            <p class="muted"><?= max(1, (int) round($pk['duration_ms'] / 60000)) ?> min · <?= count($pk['chapters']) ?> chapters</p>
            <p class="page-actions">
                <button type="button" data-play-episode><?= $progress !== null && empty($progress['completed']) && (int) $progress['position_ms'] > 0 ? 'Continue listening' : 'Play episode' ?></button>
                <a class="button text-btn" href="<?= $e($link . '#chapters') ?>">Chapters</a>
                <a class="button text-btn" href="<?= $e($link . '/transcript') ?>">Transcript</a>
            </p>
            <?php $player_episode = $featured; include __DIR__ . '/player.php'; ?>
        </div>
    </section>
    <?php $storiesIn = array_filter($pk['stories'], static fn (array $s): bool => $s['key'] !== 'weather'); if ($storiesIn !== []): ?>
    <section>
        <h2>In this edition</h2>
        <ol class="story-grid">
        <?php foreach ($storiesIn as $s): ?>
            <li class="card story-card">
                <h3><button type="button" class="link-btn" data-seek="<?= (int) $s['start_ms'] ?>" data-player="episode-player"><?= $e($s['title']) ?></button></h3>
                <p class="summary-short"><?= $e($s['summary']) ?></p>
                <p class="muted small"><?= $e(EpisodePackage::clock($s['start_ms'])) ?> · <?= count($s['sources']) ?> source<?= count($s['sources']) === 1 ? '' : 's' ?></p>
            </li>
        <?php endforeach; ?>
        </ol>
    </section>
    <?php endif; ?>
    <?php foreach ($pk['stories'] as $s): if ($s['key'] !== 'weather') { continue; } ?>
    <section class="card story-card">
        <h2><?= $e($s['title']) ?></h2>
        <p class="summary-short"><?= $e($s['summary']) ?></p>
        <p class="muted small"><a href="<?= $e(\MorningBrief\Infrastructure\Adapters\MetOfficeForecast::SOURCE_URL) ?>" rel="noopener noreferrer" target="_blank"><?= $e(\MorningBrief\Infrastructure\Adapters\MetOfficeForecast::ATTRIBUTION) ?></a></p>
    </section>
    <?php endforeach; ?>
<?php endif; ?>
<section>
    <h2>Recent episodes</h2>
    <?php if ($recent === []): ?>
        <p class="muted">The archive is empty until the first validated publication.</p>
    <?php else: ?>
        <ul class="archive-grid">
            <?php foreach ($recent as $item) { include __DIR__ . '/card.php'; } ?>
        </ul>
        <p><a href="<?= $e($url('/episodes')) ?>">See the archive</a></p>
    <?php endif; ?>
</section>
