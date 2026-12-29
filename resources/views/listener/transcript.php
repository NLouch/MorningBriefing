<?php $link = $url('/episodes/' . $episode['public_id']); ?>
<article class="episode-page">
    <p class="kicker"><a href="<?= $e($link) ?>"><?= $e($episode['title']) ?></a></p>
    <h1>Transcript</h1>
    <p class="page-actions"><a class="button text-btn" href="<?= $e($link . '/media/transcript.txt') ?>" download="transcript.txt">Download text</a><a class="button text-btn" href="<?= $e($link . '/media/transcript.vtt') ?>" download="transcript.vtt">Download captions</a></p>
    <?php $seekable = false; include __DIR__ . '/transcript-body.php'; ?>
</article>
