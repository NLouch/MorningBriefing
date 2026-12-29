<?php
$cardLink = $url('/episodes/' . $item['public_id']);
$cardMs = (int) ($item['duration_ms'] ?? 0);
?>
<li class="card episode-card">
    <a href="<?= $e($cardLink) ?>">
        <img src="<?= $e($cardLink . '/media/cover-600') ?>" width="600" height="600" alt="" loading="lazy">
        <span class="muted small"><?= $e((new DateTimeImmutable((string) $item['local_date']))->format('j M Y')) ?> · <?= max(1, (int) round($cardMs / 60000)) ?> min</span>
        <strong><?= $e($item['title']) ?></strong>
    </a>
    <p class="muted small clamp"><?= $e($item['summary'] ?? '') ?></p>
    <?php if (!empty($item['completed'])): ?><p class="small">Played</p>
    <?php elseif (!empty($item['position_ms']) && $cardMs > 0): ?><progress max="<?= $cardMs ?>" value="<?= (int) $item['position_ms'] ?>" aria-label="Listening progress"></progress><?php endif; ?>
</li>
