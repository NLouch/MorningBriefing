<?php
use MorningBrief\Domain\Package\EpisodePackage;
$tp = $episode['package'];
?>
<div class="transcript" data-transcript>
    <div class="transcript-tools">
        <label class="search-field"><span class="visually-hidden">Search the transcript</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input class="form-control" type="search" data-transcript-search placeholder="Search the transcript"></label>
        <?php if (!empty($seekable)): ?><label class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" data-follow> <span class="form-check-label">Follow playback</span></label><?php endif; ?>
    </div>
    <p class="muted" data-transcript-empty hidden>No lines match that search.</p>
    <?php foreach ($tp['chapters'] as $ch): ?>
    <section class="transcript-chapter">
        <h3><?= $e($ch['title']) ?></h3>
        <?php foreach ($tp['transcript'] as $line): if ($line['chapter_id'] !== $ch['chapter_id']) { continue; } ?>
        <p class="transcript-line" data-line="<?= (int) $line['start_ms'] ?>">
            <?php if (!empty($seekable)): ?><button type="button" class="link-btn time" data-seek="<?= (int) $line['start_ms'] ?>" data-player="episode-player"><?= $e(EpisodePackage::clock($line['start_ms'])) ?></button>
            <?php else: ?><a class="time" href="<?= $e($url('/episodes/' . $episode['public_id'] . '?t=' . (int) $line['start_ms'])) ?>"><?= $e(EpisodePackage::clock($line['start_ms'])) ?></a><?php endif; ?>
            <span><strong><?= $e($line['speaker']) ?></strong> <?= $e($line['text']) ?></span>
        </p>
        <?php endforeach; ?>
    </section>
    <?php endforeach; ?>
    <?php if (!empty($tp['weather'])): ?><p class="muted small"><a href="<?= $e(\MorningBrief\Infrastructure\Adapters\MetOfficeForecast::SOURCE_URL) ?>" rel="noopener noreferrer" target="_blank"><?= $e(\MorningBrief\Infrastructure\Adapters\MetOfficeForecast::ATTRIBUTION) ?></a></p><?php endif; ?>
</div>
