<?php $link = $url('/episodes/' . $episode['public_id']); ?>
<article class="episode-page">
    <header class="page-intro">
        <a class="back-link" href="<?= $e($link) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> <?= $e($episode['title']) ?></a>
        <h1>Transcript</h1>
        <p class="page-actions"><a class="btn btn-ghost" href="<?= $e($link . '/media/transcript.txt') ?>" download="transcript.txt"><i class="fa-solid fa-file-lines" aria-hidden="true"></i> Download text</a><a class="btn btn-ghost" href="<?= $e($link . '/media/transcript.vtt') ?>" download="transcript.vtt"><i class="fa-solid fa-closed-captioning" aria-hidden="true"></i> Download captions</a></p>
    </header>
    <div class="surface"><?php $seekable = false; include __DIR__ . '/transcript-body.php'; ?></div>
</article>
