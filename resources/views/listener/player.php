<?php
$pl = $player_episode;
$plPkg = $pl['package'];
$plBase = $url('/episodes/' . $pl['public_id']);
$resume = $progress !== null && empty($progress['completed']) ? (int) $progress['position_ms'] : 0;
?>
<div class="player" data-player-root data-progress="<?= $e($url('/api/episodes/' . $pl['public_id'] . '/progress')) ?>" data-csrf="<?= $e($csrf) ?>" data-resume="<?= $resume ?>" data-title="<?= $e($pl['title']) ?>" data-show="<?= $e($plPkg['show']) ?>" data-art="<?= $e($plBase . '/media/cover-600') ?>">
    <audio controls preload="metadata" id="episode-player" src="<?= $e($plBase . '/media/audio.mp3') ?>">Your browser does not support audio playback.</audio>
    <div class="player-controls">
        <button type="button" class="text-btn" data-skip="-15" aria-label="Back 15 seconds">−15s</button>
        <button type="button" class="text-btn" data-skip="30" aria-label="Forward 30 seconds">+30s</button>
        <button type="button" class="text-btn" data-chapter-step="-1">Previous chapter</button>
        <button type="button" class="text-btn" data-chapter-step="1">Next chapter</button>
        <label class="player-speed">Speed
            <select data-speed>
                <?php foreach (['0.75', '1', '1.25', '1.5', '1.75', '2'] as $rate): ?><option value="<?= $rate ?>" <?= $rate === '1' ? 'selected' : '' ?>><?= $rate ?>×</option><?php endforeach; ?>
            </select>
        </label>
        <button type="button" class="text-btn" data-restart <?= $resume > 0 ? '' : 'hidden' ?>>Start over</button>
    </div>
    <p class="player-now" aria-live="polite" data-now-playing></p>
    <p class="error" role="alert" data-player-error hidden>The audio could not be loaded. <button type="button" class="text-btn" data-retry>Try again</button></p>
    <ol hidden data-chapter-map>
        <?php foreach ($plPkg['chapters'] as $ch): ?><li data-id="<?= $e($ch['chapter_id']) ?>" data-start="<?= (int) $ch['start_ms'] ?>"><?= $e($ch['title']) ?></li><?php endforeach; ?>
    </ol>
</div>
