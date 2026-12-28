<article>
    <p class="kicker">Published episode</p>
    <h1><?= $e($episode['title']) ?></h1>
    <p><?= $e($episode['summary'] ?? '') ?></p>
    <p class="muted">Synthetic narration. Chapters and transcript appear after assembly is verified.</p>
    <audio controls preload="none">
        Your browser does not support audio playback.
    </audio>
</article>
