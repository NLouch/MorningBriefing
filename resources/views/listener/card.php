<?php
$cardLink = $url('/episodes/' . $item['public_id']);
$cardMs = (int) ($item['duration_ms'] ?? 0);
?>
<li class="episode-card">
    <a href="<?= $e($cardLink) ?>">
        <span class="episode-thumb">
            <img src="<?= $e($cardLink . '/media/cover-600') ?>" width="600" height="600" alt="" loading="lazy">
            <span class="episode-play" aria-hidden="true"><i class="fa-solid fa-play"></i></span>
        </span>
        <span class="episode-info">
            <span class="muted small"><?= $e((new DateTimeImmutable((string) $item['local_date']))->format('j M Y')) ?> · <?= max(1, (int) round($cardMs / 60000)) ?> min</span>
            <strong><?= $e($item['title']) ?></strong>
            <span class="muted small clamp"><?= $e($item['summary'] ?? '') ?></span>
            <?php if (!empty($item['completed'])): ?><span class="badge rounded-pill played-badge"><i class="fa-solid fa-check" aria-hidden="true"></i> Played</span>
            <?php elseif (!empty($item['position_ms']) && $cardMs > 0): ?><progress max="<?= $cardMs ?>" value="<?= (int) $item['position_ms'] ?>" aria-label="Listening progress"></progress><?php endif; ?>
        </span>
    </a>
</li>
