<?php
use MorningBrief\Domain\Package\EpisodePackage;
$pk = $episode['package'];
$link = $url('/episodes/' . $episode['public_id']);
$choices = [
    'interest' => ['more' => 'More like this', 'less' => 'Less like this', 'not_interested' => 'Not interested'],
    'novelty' => ['already_knew' => 'Already knew this'],
    'depth' => ['too_much' => 'Too much detail', 'not_enough' => 'Not enough detail'],
];
?>
<article class="episode-page">
    <section class="hero">
        <img class="cover" src="<?= $e($link . '/media/cover-600') ?>" srcset="<?= $e($link . '/media/cover-600') ?> 600w, <?= $e($link . '/media/cover-1200') ?> 1200w" sizes="(min-width: 768px) 20rem, 90vw" width="600" height="600" alt="Cover art for <?= $e($episode['title']) ?>">
        <div class="hero-body">
            <p class="kicker"><?= $e((new DateTimeImmutable($pk['local_date']))->format('l j F Y')) ?> · <?= max(1, (int) round($pk['duration_ms'] / 60000)) ?> min</p>
            <h1><?= $e($episode['title']) ?></h1>
            <p><?= $e($episode['summary'] ?? '') ?></p>
            <?php $player_episode = $episode; include __DIR__ . '/player.php'; ?>
            <p class="small"><a href="<?= $e($link . '/media/audio.mp3') ?>" download="<?= $e($episode['slug']) ?>.mp3">Download MP3</a> · <a href="<?= $e($link . '/transcript') ?>">Full transcript</a></p>
        </div>
    </section>

    <section id="chapters">
        <h2>Chapters</h2>
        <ol class="chapter-list">
        <?php foreach ($pk['chapters'] as $ch): ?>
            <li><button type="button" class="link-btn chapter" data-seek="<?= (int) $ch['start_ms'] ?>" data-player="episode-player" data-chapter="<?= $e($ch['chapter_id']) ?>"><span class="time"><?= $e(EpisodePackage::clock($ch['start_ms'])) ?></span><span><?= $e($ch['title']) ?></span></button></li>
        <?php endforeach; ?>
        </ol>
    </section>

    <?php if ($pk['stories'] !== []): ?>
    <section id="stories">
        <h2>Stories and sources</h2>
        <ol class="story-grid">
        <?php foreach ($pk['stories'] as $s): ?>
            <li class="card story-card">
                <h3><button type="button" class="link-btn" data-seek="<?= (int) $s['start_ms'] ?>" data-player="episode-player"><?= $e($s['title']) ?></button></h3>
                <p><?= $e($s['summary']) ?></p>
                <ul class="sources small">
                <?php foreach ($s['sources'] as $src): ?>
                    <li><a href="<?= $e($src['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($src['publisher']) ?>: <?= $e($src['title']) ?></a><?= $src['published'] !== '' ? ' · ' . $e(substr($src['published'], 0, 10)) : '' ?></li>
                <?php endforeach; ?>
                </ul>
                <?php if ($s['story_id'] !== null): ?>
                <details class="feedback" data-feedback="<?= $e($url('/api/stories/' . $s['story_id'] . '/feedback')) ?>" data-episode="<?= $e($episode['public_id']) ?>" data-csrf="<?= $e($csrf) ?>">
                    <summary>Feedback</summary>
                    <div class="feedback-options">
                    <?php foreach ($choices as $dim => $opts): foreach ($opts as $val => $label): ?>
                        <button type="button" class="text-btn" data-dimension="<?= $dim ?>" data-value="<?= $val ?>" aria-pressed="<?= ($feedback[$s['story_id']][$dim] ?? '') === $val ? 'true' : 'false' ?>"><?= $label ?></button>
                    <?php endforeach; endforeach; ?>
                    </div>
                    <p class="small muted" role="status" data-feedback-status></p>
                </details>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ol>
    </section>
    <?php endif; ?>

    <section id="transcript">
        <h2>Transcript</h2>
        <?php $seekable = true; include __DIR__ . '/transcript-body.php'; ?>
    </section>

    <section id="notes" class="show-notes">
        <h2>About this episode</h2>
        <?php foreach ($pk['disclosures'] as $d): ?><p class="muted small"><?= $e($d) ?></p><?php endforeach; ?>
    </section>
</article>
