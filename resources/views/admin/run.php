<h1>Run inspector</h1>
<p><?= $e($run['public_id']) ?> · <?= $e($run['state']) ?></p>
<?php if (!empty($run['error_summary'])): ?><p class="error"><?= $e($run['error_summary']) ?></p><?php endif; ?>
<?php include __DIR__ . '/fixture-preview.php'; ?>
<ol class="timeline">
<?php foreach ($stages as $stage): ?>
    <li>
        <strong><?= $e($stage['stage_key']) ?></strong>
        <span><?= $e($stage['state']) ?></span>
        <?php if (!empty($stage['error_summary'])): ?><em><?= $e($stage['error_summary']) ?></em><?php endif; ?>
        <?php
            $progress = json_decode((string) ($stage['progress_json'] ?? ''), true);
        ?>
        <?php if (is_array($progress)): ?>
            <p class="muted-admin">
                <?php if (isset($progress['articles'])): ?>articles <?= (int) $progress['articles'] ?><?php endif; ?>
                <?php if (isset($progress['rejected'])): ?> · rejected <?= (int) $progress['rejected'] ?><?php endif; ?>
                <?php if (isset($progress['clusters'])): ?>clusters <?= (int) $progress['clusters'] ?><?php endif; ?>
                <?php if (isset($progress['included'])): ?> · included <?= (int) $progress['included'] ?><?php endif; ?>
                <?php if (isset($progress['researched'])): ?>research packets <?= (int) $progress['researched'] ?><?php endif; ?>
                <?php if (isset($progress['segments'])): ?>script segments <?= (int) $progress['segments'] ?><?php endif; ?>
                <?php if (isset($progress['clips'])): ?> · fixture clips <?= (int) $progress['clips'] ?><?php endif; ?>
                <?php if (isset($progress['duration_ms']) && isset($progress['assembly_artifact_id'])): ?>fixture assembly <?= (int) $progress['duration_ms'] ?>ms<?php endif; ?>
                <?php if (isset($progress['artwork_artifact_id'], $progress['width'], $progress['height'])): ?>fixture artwork <?= (int) $progress['width'] ?>×<?= (int) $progress['height'] ?><?php endif; ?>
                <?php if (isset($progress['package_artifact_id'])): ?>fixture package · <?= (int) ($progress['chapters'] ?? 0) ?> chapters · <?= (int) ($progress['transcript_lines'] ?? 0) ?> transcript lines<?php endif; ?>
                <?php if (isset($progress['validation_artifact_id'])): ?>fixture checks passed <?= (int) ($progress['checks_passed'] ?? 0) ?> of <?= (int) ($progress['checks_total'] ?? 0) ?><?php endif; ?>
            </p>
        <?php endif; ?>
    </li>
<?php endforeach; ?>
</ol>
<?php if (!empty($rejections)): ?>
    <h2>Ingest rejections</h2>
    <ul class="plain">
        <?php foreach ($rejections as $rejection): ?>
            <li><?= $e($rejection['reason']) ?><?php if (!empty($rejection['scope'])): ?> · <?= $e($rejection['scope']) ?><?php endif; ?> · <?= $e($rejection['title_redacted'] ?? '') ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if (!empty($selections)): ?>
    <p><a href="<?= $e($url('/admin/editor')) ?>">Open editorial studio</a></p>
    <?php foreach ($selections as $card): ?>
        <?php if (empty($card['claims'])) { continue; } ?>
        <h2><?= $e($card['canonical_title']) ?></h2>
        <ul class="plain">
            <?php foreach ($card['claims'] as $claim): ?>
                <li><?= $e($claim['classification']) ?> · <?= $e($claim['status']) ?> · <?= $e($claim['text']) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endforeach; ?>
<?php endif; ?>
<?php if (!empty($script['segments'])): ?>
    <h2>Fixture script</h2>
    <?php foreach ($script['segments'] as $segment): ?>
        <p><strong>Presenter <?= $e($segment['speaker_id']) ?></strong> · <?= $e($segment['display_text']) ?></p>
    <?php endforeach; ?>
<?php endif; ?>
<?php
    $playable = array_values(array_filter($clips ?? [], static fn (array $clip): bool => !empty($clip['clip_artifact_id'])));
?>
<?php if ($playable !== []): ?>
    <h2>Fixture audio</h2>
    <p class="notice-admin">These clips are labelled fixture tones, not speech. They cannot become a published edition.</p>
    <?php foreach ($playable as $clip): ?>
        <p><strong>Presenter <?= $e($clip['speaker']) ?></strong> · <?= $e($clip['display_text']) ?></p>
        <audio controls preload="none" src="<?= $e($url('/admin/clips/' . (int) $clip['clip_artifact_id'])) ?>">Your browser does not support audio playback.</audio>
    <?php endforeach; ?>
<?php endif; ?>
