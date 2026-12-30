<?php
    $utc = new \DateTimeZone('UTC');
    $london = new \DateTimeZone('Europe/London');
    $feedResults = $feed_results ?? [];
    $failedFeeds = array_values(array_filter($feedResults, static fn (array $f): bool => !empty($f['error_code'])));
    $cutoff = !empty($run['cutoff_at']) ? (new \DateTimeImmutable((string) $run['cutoff_at'], $utc))->setTimezone($london) : null;
    $earlyCutoff = !empty($run['cutoff_at']) && ($run['cutoff_at'] ?? null) === ($run['scheduled_at'] ?? null);
    $pendingRun = in_array($run['state'] ?? '', ['queued', 'running', 'waiting_retry'], true);
?>
<section class="card live-feeds" aria-label="Live-feed run">
    <p class="live-kicker">Live-feed run · real news</p>
    <h2>Real stories from your feeds</h2>
    <?php if (!empty($automatic)): ?>
    <p>This scheduled run is produced automatically from your enabled news feeds, covering the <?= (int) $automatic['hours_back'] ?> <?= (int) $automatic['hours_back'] === 1 ? 'hour' : 'hours' ?> before its cutoff. Each paid step stays within your budget limits.</p>
    <?php else: ?>
    <p>This run only goes as far as selection on its own. It ingests your enabled news feeds, then clusters and scores their stories. If the deal and advert filter is on, selection waits until you review its cost and confirm it. Paid OpenAI research and scripting run only after you confirm them. Review audio is made only after a separate confirmation. Publication stays off and no episode is created.</p>
    <?php endif; ?>
    <?php if ($cutoff !== null): ?>
        <p class="muted-admin">News cutoff for this run: <?= $e($cutoff->format('D j M Y H:i')) ?> UK time. <?= !empty($automatic) ? 'It uses this scheduled run\'s cutoff.' : ($earlyCutoff
            ? 'It was started before the day\'s scheduled cutoff, so it covers the lookback window up to when it was started.'
            : 'It uses the day\'s scheduled cutoff. Stories published after that are listed as after cutoff.') ?></p>
    <?php endif; ?>
    <?php if ($pendingRun && empty($automatic)): ?>
        <form method="post" action="<?= $e($url('/admin/worker')) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <button class="btn btn-primary" type="submit">Run worker now</button>
        </form>
    <?php endif; ?>
    <?php if ($feedResults !== []): ?>
        <h3>Feed results<?php if ($failedFeeds !== []): ?> · <span class="live-fail"><?= count($failedFeeds) ?> of <?= count($feedResults) ?> failed</span><?php endif; ?></h3>
        <ul class="live-feed-list">
            <?php foreach ($feedResults as $feed): ?>
                <?php $c = $feed['counts']; $failed = !empty($feed['error_code']); ?>
                <li class="<?= $failed ? 'is-fail' : 'is-pass' ?>">
                    <strong><?= $failed ? 'Failed' : 'OK' ?> · <?= $e($feed['publisher'] ?: $feed['host']) ?></strong>
                    <span class="muted-admin"><?= $e($feed['host']) ?></span>
                    <?php if ($failed): ?>
                        <span class="live-fail"><?= $e((string) ($c['message'] ?? $feed['error_code'])) ?></span>
                    <?php else: ?>
                        <span><?= (int) ($c['items'] ?? 0) ?> items · <?= (int) ($c['saved'] ?? 0) ?> new · <?= (int) ($c['duplicates'] ?? 0) ?> seen before · <?= (int) ($c['rejected'] ?? 0) ?> rejected<?php if (!empty($c['newest_at'])): ?> · newest <?= $e((new \DateTimeImmutable((string) $c['newest_at'], $utc))->setTimezone($london)->format('j M H:i')) ?> UK<?php endif; ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
