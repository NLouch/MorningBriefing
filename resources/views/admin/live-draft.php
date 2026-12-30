<?php
use MorningBrief\Domain\Budget\Money;
$ld = $live_draft ?? null;
$d = $ld['draft'] ?? null;
$ldMoney = static fn (int $m): string => $m > 0 && $m < 10000 ? 'under £0.01' : Money::gbpFromMicros((int) (round($m / 10000) * 10000));
$ldAbout = static fn (int $m): string => Money::gbpFromMicros(max($m > 0 ? 10000 : 0, (int) (round($m / 10000) * 10000)));
$ldUrl = $url('/admin/runs/' . $run['public_id'] . '/live-draft');
if ($d !== null || !empty($ld['eligible'])): ?>
<section class="card live-feeds live-draft" id="live-draft" aria-label="Live draft">
    <p class="live-kicker">Live draft · not published</p>
    <h2>Live research and script</h2>
    <?php if ($d === null): ?>
        <p>Research the included stories and write a two-presenter script with OpenAI. You will see the estimated cost before anything is spent.</p>
        <p><a class="btn btn-primary" href="<?= $e($ldUrl) ?>">Review cost</a></p>
    <?php else: $pr = $ld['progress']; ?>
        <p class="muted-admin">This is an unpublished draft. Publication stays off. Research uses <?= isset($d['plan']['version']) ? 'headlines and short source excerpts' : 'the stored feed headlines and short summaries only' ?>.</p>
        <p><?= isset($live_audio) && $live_audio !== null ? 'Run spend' : 'Spent' ?> <?= $e($ldMoney($ld['spend']['committed'])) ?><?= $ld['spend']['reserved'] > 0 ? ' · ' . $e($ldMoney($ld['spend']['reserved'])) . ' reserved' : '' ?> <span class="muted-admin">· estimated <?= $e($ldAbout((int) $d['estimate_micros'])) ?>, limit for this confirmation <?= $e(Money::gbpFromMicros((int) (ceil((int) $d['ceiling_micros'] / 10000) * 10000))) ?></span></p>
        <?php if ($d['state'] === 'active'): ?>
            <form method="post" action="<?= $e($ldUrl . '/advance') ?>" class="live-draft-progress" data-live-draft data-done="<?= (int) $pr['done'] ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <p role="status" aria-live="polite" data-live-draft-label><?= $e($pr['label']) ?></p>
                <progress max="<?= (int) $pr['total'] ?>" value="<?= (int) $pr['done'] ?>" aria-label="Live draft progress"></progress>
                <button type="submit" class="btn btn-outline-secondary text-btn">Check progress</button>
            </form>
            <p class="muted-admin"><?= ($automatic['state'] ?? '') === 'active' ? 'The cron job is carrying this run forward. You can close this page.' : 'Keep this page open. Each request runs on OpenAI\'s side and progress updates automatically.' ?></p>
        <?php elseif ($d['state'] === 'failed'): ?>
            <p class="alert alert-danger error" role="alert"><?= $e((string) $d['error_summary']) ?></p>
            <?php if ($ld['eligible']): ?><p><a class="btn btn-primary" href="<?= $e($ldUrl) ?>">Review cost to try again</a></p><?php endif; ?>
        <?php else: ?>
            <p class="alert alert-success ok-text">The live draft is ready for review. <a href="#live-audio">Go to review audio</a></p>
        <?php endif; ?>

        <?php $wx = $d['plan']['weather']['result'] ?? null; if ($wx !== null): ?>
            <p class="muted-admin" id="live-weather"><?= $wx['status'] === 'ok'
                ? 'Weather for ' . $e($wx['packet']['weather']['place']) . ' included. Powered by Met Office data. Free Met Office plan, no charge.'
                : 'Weather skipped: ' . $e((string) ($wx['reason'] ?? '')) ?></p>
        <?php endif; ?>

        <?php if (!empty($script['live'])):
            $byChapter = [];
            foreach ($script['segments'] as $seg) { $byChapter[$seg['chapter_id']][] = $seg; }
            $mins = static fn (int $s): string => $s < 60 ? $s . ' sec' : intdiv($s, 60) . ' min' . ($s % 60 ? ' ' . ($s % 60) . ' sec' : ''); ?>
            <div class="live-draft-block">
                <h3><?= $e($script['title']) ?></h3>
                <p><?= $e($script['synopsis']) ?></p>
                <p class="muted-admin">Estimated duration <?= $e($mins((int) $script['estimated_seconds'])) ?> · target <?= $e($mins((int) $script['target_seconds'])) ?> · written by <?= $e($d['plan']['models']['script']) ?></p>
                <?php foreach ($script['chapters'] as $ch): ?>
                    <details class="live-chapter" open>
                        <summary><?= (int) $ch['order'] ?>. <?= $e($ch['title']) ?> <span class="muted-admin">· <?= $e($mins(array_sum(array_column($byChapter[$ch['chapter_id']] ?? [], 'estimated_seconds')))) ?></span></summary>
                        <ul class="live-lines">
                        <?php foreach ($byChapter[$ch['chapter_id']] ?? [] as $seg): ?>
                            <li class="speaker-<?= $e(strtolower($seg['speaker_id'])) ?>">
                                <strong><?= $e($d['plan']['hosts'][$seg['speaker_id']]) ?></strong> <span class="muted-admin">· <?= (int) $seg['estimated_seconds'] ?>s</span>
                                <p><?= $e($seg['display_text']) ?></p>
                                <?php if ($seg['claim_ids'] !== []): ?><p class="muted-admin live-refs">Claims: <?php foreach ($seg['claim_ids'] as $ref): ?><a href="#claim-<?= $e($ref) ?>"><?= $e($ref) ?></a> <?php endforeach; ?></p><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($ld['packets'] !== []): ?>
            <div class="live-draft-block">
                <h3>Research claims</h3>
                <?php $omitted = count($d['plan']['stories']) - count(array_filter($ld['packets'], static fn (array $pk): bool => $pk['key'] !== 'weather'));
                if ($omitted > 0 && $d['stage'] !== 'research'): ?><p class="muted-admin"><?= $omitted ?> <?= $omitted === 1 ? 'story was' : 'stories were' ?> left out because no usable claims were found.</p><?php endif; ?>
                <?php foreach ($ld['packets'] as $pk): $srcs = array_column($pk['sources'], null, 'source_id'); ?>
                    <article class="live-story">
                        <h4><?= $e($pk['headline']) ?></h4>
                        <p><?= $e($pk['synopsis']) ?></p>
                        <ul class="live-feed-list">
                        <?php foreach ($pk['claims'] as $c): ?>
                            <li id="claim-<?= $e($c['claim_id']) ?>">
                                <span><strong><?= $e($c['claim_id']) ?></strong> · <?= $e(str_replace('_', ' ', $c['classification'])) ?> · <?= $e($c['status']) ?> · <?= $e($c['corroboration']) ?></span>
                                <span><?= $e($c['assertion']) ?></span>
                                <?php if ($c['qualification'] !== ''): ?><span class="muted-admin"><?= $e($c['qualification']) ?></span><?php endif; ?>
                                <span>Source: <?php foreach ($c['source_ids'] as $ref): ?><a href="<?= $e($srcs[$ref]['canonical_url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($srcs[$ref]['publisher']) ?></a><?= ($srcs[$ref]['source_type'] ?? '') === 'article_excerpt' ? ' (page excerpt)' : '' ?> <?php endforeach; ?></span>
                            </li>
                        <?php endforeach; ?>
                        </ul>
                        <?php if ($pk['unknowns'] !== []): ?><p class="muted-admin">Unclear from the sources: <?= $e(implode(' ', $pk['unknowns'])) ?></p><?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
