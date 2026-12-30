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
    <a class="back-link" href="<?= $e($url('/episodes')) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Archive</a>
    <section class="hero">
        <img class="hero-backdrop" src="<?= $e($link . '/media/cover-600') ?>" alt="" aria-hidden="true">
        <div class="hero-cover"><img class="cover" src="<?= $e($link . '/media/cover-600') ?>" srcset="<?= $e($link . '/media/cover-600') ?> 600w, <?= $e($link . '/media/cover-1200') ?> 1200w" sizes="(min-width: 768px) 22rem, 90vw" width="600" height="600" alt="Cover art for <?= $e($episode['title']) ?>"></div>
        <div class="hero-body">
            <p class="kicker"><?= $e((new DateTimeImmutable($pk['local_date']))->format('l j F Y')) ?> · <?= max(1, (int) round($pk['duration_ms'] / 60000)) ?> min</p>
            <h1><?= $e($episode['title']) ?></h1>
            <p class="hero-summary"><?= $e($episode['summary'] ?? '') ?></p>
            <?php $player_episode = $episode; include __DIR__ . '/player.php'; ?>
            <p class="page-actions"><a class="btn btn-ghost" href="<?= $e($link . '/media/audio.mp3') ?>" download="<?= $e($episode['slug']) ?>.mp3"><i class="fa-solid fa-download" aria-hidden="true"></i> Download MP3</a> <a class="btn btn-ghost" href="<?= $e($link . '/transcript') ?>"><i class="fa-solid fa-align-left" aria-hidden="true"></i> Full transcript</a></p>
        </div>
    </section>

    <nav class="jump-nav" aria-label="On this page">
        <a href="#chapters">Chapters</a>
        <?php if ($pk['stories'] !== []): ?><a href="#stories">Stories</a><?php endif; ?>
        <a href="#transcript">Transcript</a>
        <a href="#notes">About</a>
    </nav>

    <div class="row g-4 g-xl-5">
    <section id="chapters" class="col-lg-5">
        <h2>Chapters</h2>
        <ol class="chapter-list">
        <?php foreach ($pk['chapters'] as $ch): ?>
            <li><button type="button" class="link-btn chapter" data-seek="<?= (int) $ch['start_ms'] ?>" data-player="episode-player" data-chapter="<?= $e($ch['chapter_id']) ?>"><span class="time"><?= $e(EpisodePackage::clock($ch['start_ms'])) ?></span><span><?= $e($ch['title']) ?></span><i class="fa-solid fa-play" aria-hidden="true"></i></button></li>
        <?php endforeach; ?>
        </ol>
    </section>

    <?php if ($pk['stories'] !== []): ?>
    <section id="stories" class="col-lg-7">
        <h2>Stories and sources</h2>
        <ol class="story-grid story-stack">
        <?php foreach ($pk['stories'] as $s): ?>
            <li class="story-card">
                <h3><button type="button" class="link-btn" data-seek="<?= (int) $s['start_ms'] ?>" data-player="episode-player"><?= $e($s['title']) ?></button></h3>
                <p><?= $e($s['summary']) ?></p>
                <ul class="sources small">
                <?php foreach ($s['sources'] as $src): ?>
                    <li><a href="<?= $e($src['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($src['publisher']) ?>: <?= $e($src['title']) ?></a><?= $src['published'] !== '' ? ' · ' . $e(substr($src['published'], 0, 10)) : '' ?></li>
                <?php endforeach; ?>
                </ul>
                <?php if ($s['story_id'] !== null): ?>
                <details class="feedback" data-feedback="<?= $e($url('/api/stories/' . $s['story_id'] . '/feedback')) ?>" data-episode="<?= $e($episode['public_id']) ?>" data-csrf="<?= $e($csrf) ?>">
                    <summary><i class="fa-regular fa-comment" aria-hidden="true"></i> Feedback</summary>
                    <div class="feedback-options">
                    <?php foreach ($choices as $dim => $opts): foreach ($opts as $val => $label): ?>
                        <button type="button" class="btn btn-sm btn-ghost" data-dimension="<?= $dim ?>" data-value="<?= $val ?>" aria-pressed="<?= ($feedback[$s['story_id']][$dim] ?? '') === $val ? 'true' : 'false' ?>"><?= $label ?></button>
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
    </div>

    <section id="transcript" class="surface">
        <h2>Transcript</h2>
        <?php $seekable = true; include __DIR__ . '/transcript-body.php'; ?>
    </section>

    <section id="notes" class="show-notes surface">
        <h2>About this episode</h2>
        <?php foreach ($pk['disclosures'] as $d): ?><p class="muted small"><?= $e($d) ?></p><?php endforeach; ?>
    </section>
</article>
