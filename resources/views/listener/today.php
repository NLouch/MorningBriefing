<?php
$local = new DateTimeImmutable('now', new DateTimeZone('Europe/London'));
?>
<p class="kicker"><?= $e(strtoupper($local->format('l j F'))) ?> · Daily edition</p>
<h1>Your morning, in focus.</h1>
<?php if (!$latest): ?>
    <section class="hero-card">
        <p class="lede">The first edition is not published yet. When a validated programme is ready, it will appear here.</p>
        <?php if ($run && in_array($run['state'], ['queued', 'running', 'waiting_retry', 'validating'], true)): ?>
            <p class="status">Today’s edition is being prepared.</p>
        <?php elseif ($run && in_array($run['state'], ['failed', 'cancelled'], true)): ?>
            <p class="status">Today’s edition is not available. The previous published programme remains the latest if one exists.</p>
        <?php else: ?>
            <p class="status">No published edition is available yet.</p>
        <?php endif; ?>
        <p><a class="button" href="<?= $e($url('/feed')) ?>">Feed setup</a> <a href="<?= $e($url('/admin')) ?>">Open newsroom</a></p>
    </section>
<?php else: ?>
    <section class="hero">
        <div class="cover" aria-hidden="true"></div>
        <div>
            <p class="kicker"><?= $e($latest['published_at']) ?></p>
            <h2><?= $e($latest['title']) ?></h2>
            <p><?= $e($latest['summary'] ?? '') ?></p>
            <p><a class="button" href="<?= $e($url('/episodes/' . $latest['public_id'])) ?>">Open episode</a></p>
        </div>
    </section>
<?php endif; ?>
<section>
    <h2>Recent episodes</h2>
    <?php if ($recent === []): ?>
        <p class="muted">The archive is empty until the first validated publication.</p>
    <?php else: ?>
        <ul class="card-list">
            <?php foreach ($recent as $episode): ?>
                <li><a href="<?= $e($url('/episodes/' . $episode['public_id'])) ?>"><?= $e($episode['title']) ?></a></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
