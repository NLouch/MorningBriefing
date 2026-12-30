<?php
$pl = $player_episode;
$plPkg = $pl['package'];
$plBase = $url('/episodes/' . $pl['public_id']);
$resume = $progress !== null && empty($progress['completed']) ? (int) $progress['position_ms'] : 0;
?>
<div class="player" data-player-root data-progress="<?= $e($url('/api/episodes/' . $pl['public_id'] . '/progress')) ?>" data-csrf="<?= $e($csrf) ?>" data-resume="<?= $resume ?>" data-title="<?= $e($pl['title']) ?>" data-show="<?= $e($plPkg['show']) ?>" data-art="<?= $e($plBase . '/media/cover-600') ?>">
    <audio controls preload="metadata" id="episode-player" src="<?= $e($plBase . '/media/audio.mp3') ?>">Your browser does not support audio playback.</audio>
    <div class="player-head">
        <span class="eq" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
        <div class="player-meta">
            <span class="player-label">Now playing</span>
            <p class="player-now" aria-live="polite" data-now-playing></p>
        </div>
    </div>
    <div class="player-scrub" data-scrub hidden>
        <input type="range" class="form-range" min="0" max="<?= max(1, (int) round($plPkg['duration_ms'] / 1000)) ?>" step="1" value="0" data-seekbar aria-label="Seek through the episode">
        <div class="player-times"><span data-elapsed>0:00</span><span data-remaining>-<?= $e(\MorningBrief\Domain\Package\EpisodePackage::clock($plPkg['duration_ms'])) ?></span></div>
    </div>
    <div class="player-controls">
        <button type="button" class="player-btn" data-chapter-step="-1" aria-label="Previous chapter" title="Previous chapter"><i class="fa-solid fa-backward-step" aria-hidden="true"></i></button>
        <button type="button" class="player-btn player-skip" data-skip="-15" aria-label="Back 15 seconds" title="Back 15 seconds"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i><small>15</small></button>
        <button type="button" class="player-main" data-toggle-play aria-label="Play" hidden><i class="fa-solid fa-play" aria-hidden="true"></i></button>
        <button type="button" class="player-btn player-skip" data-skip="30" aria-label="Forward 30 seconds" title="Forward 30 seconds"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i><small>30</small></button>
        <button type="button" class="player-btn" data-chapter-step="1" aria-label="Next chapter" title="Next chapter"><i class="fa-solid fa-forward-step" aria-hidden="true"></i></button>
    </div>
    <div class="player-extra">
        <label class="player-speed"><i class="fa-solid fa-gauge-high" aria-hidden="true"></i><span class="visually-hidden">Speed</span>
            <select class="form-select form-select-sm" data-speed>
                <?php foreach (['0.75', '1', '1.25', '1.5', '1.75', '2'] as $rate): ?><option value="<?= $rate ?>" <?= $rate === '1' ? 'selected' : '' ?>><?= $rate ?>×</option><?php endforeach; ?>
            </select>
        </label>
        <button type="button" class="btn btn-sm btn-ghost" data-restart <?= $resume > 0 ? '' : 'hidden' ?>><i class="fa-solid fa-arrow-rotate-left" aria-hidden="true"></i> Start over</button>
    </div>
    <p class="alert alert-danger error" role="alert" data-player-error hidden>The audio could not be loaded. <button type="button" class="btn btn-sm btn-outline-danger" data-retry>Try again</button></p>
    <ol hidden data-chapter-map>
        <?php foreach ($plPkg['chapters'] as $ch): ?><li data-id="<?= $e($ch['chapter_id']) ?>" data-start="<?= (int) $ch['start_ms'] ?>"><?= $e($ch['title']) ?></li><?php endforeach; ?>
    </ol>
</div>
