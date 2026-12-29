<?php
use MorningBrief\Domain\Budget\Money;
$q = $quote;
$plan = $q['plan'];
$up = static fn (int $m): string => Money::gbpFromMicros((int) (ceil($m / 10000) * 10000));
$about = static fn (int $m): string => $m > 0 && $m < 10000 ? 'under £0.01' : Money::gbpFromMicros((int) (round($m / 10000) * 10000));
$base = $url('/admin/runs/' . $run['public_id'] . '/finish');
$option = static fn (string $audio, string $art): string => $base . '?' . http_build_query(['audio' => $audio, 'art' => $art]);
$cc = array_values(array_filter($plan['calls'], static fn (array $c): bool => $c['role'] === 'cloudconvert'));
$img = array_values(array_filter($plan['calls'], static fn (array $c): bool => $c['role'] === 'image'));
?>
<h1>Finish episode</h1>
<p class="notice-admin">This masters the audio, makes cover art and packages the episode for your review. Nothing is published until you publish it separately.</p>
<?php if ($mock): ?><p class="notice-admin">This local preview uses mock provider endpoints.</p><?php endif; ?>
<?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>

<div class="setup-grid">
<section class="setup-card">
    <h2>Audio</h2>
    <?php if ($plan['audio'] === 'master'): ?>
        <p><strong>Master with CloudConvert.</strong> Mono, 44.1 kHz, 96 kbps CBR, about −19 LUFS and true peak no higher than −1 dBTP. The result is measured again before it is accepted.</p>
        <?php if (isset($q['kept']['master'])): ?><p class="ok-text">The mastered audio from the last attempt is kept at no cost.</p><?php endif; ?>
        <p class="muted-admin">No CloudConvert account yet? Sign up at cloudconvert.com, create an API key with task.read, task.write and user.read, then save it and a credit price in <a href="<?= $e($url('/admin/setup?step=credentials')) ?>">provider setup</a>.</p>
        <p><a href="<?= $e($option('unmastered', $plan['art'])) ?>">Use the unmastered review audio instead</a></p>
    <?php else: ?>
        <p class="bad-text">Unmastered fallback.</p>
        <p>The review mix is used as it is. Loudness is not normalised and the episode is labelled as unmastered.</p>
        <p><a href="<?= $e($option('master', $plan['art'])) ?>">Master with CloudConvert</a></p>
    <?php endif; ?>
</section>
<section class="setup-card">
    <h2>Cover art</h2>
    <?php if ($plan['art'] === 'generate'): ?>
        <p><strong>Generate with OpenAI</strong> (<?= $e($plan['image_model'] ?: 'no image model set') ?>). An illustration of the lead story, with your logo, title and date added on top.</p>
        <?php if (isset($q['kept']['art'])): ?><p class="ok-text">The image from the last attempt is kept at no cost.</p><?php endif; ?>
        <p class="muted-admin">If the image cannot be made, a branded fallback cover is used.</p>
        <p><a href="<?= $e($option($plan['audio'], 'fallback')) ?>">Use the branded fallback cover instead</a></p>
    <?php else: ?>
        <p><strong>Branded fallback cover.</strong> Neutral shapes with your branding, title and date. No image is generated.</p>
        <?php if ($gd): ?><p><a href="<?= $e($option($plan['audio'], 'generate')) ?>">Generate cover art with OpenAI</a></p><?php endif; ?>
    <?php endif; ?>
</section>
</div>

<section class="live-feeds" aria-label="Cost estimate">
    <h2>Estimated cost</h2>
    <p class="live-draft-total"><?= $q['max_micros'] === 0 ? '£0.00' : 'About ' . $e($about($q['typical_micros'])) ?></p>
    <?php if ($q['max_micros'] > 0): ?><p>At most <?= $e($up($q['max_micros'])) ?> will be reserved, including headroom.</p><?php endif; ?>
    <ul class="live-feed-list">
        <?php if ($cc !== []): ?><li><strong>CloudConvert mastering</strong><span>2 jobs · about <?= array_sum(array_column($cc, 'units')) ?> credits · <?= $e($about(array_sum(array_column($cc, 'typical_micros')))) ?></span></li><?php endif; ?>
        <?php if ($img !== []): ?><li><strong>OpenAI cover art</strong><span>1 image · <?= $e($about($img[0]['typical_micros'])) ?></span></li><?php endif; ?>
        <li><strong>Packaging and checks</strong><span>MP3 tags, chapters, transcript, show notes and a feed check. No cost.</span></li>
    </ul>
    <p class="muted-admin">This run has spent <?= $e($about($q['spent_micros'])) ?> so far.</p>
    <?php if ($q['warning'] && $q['allowed']): ?><p class="bad-text">The maximum for finishing would pass your spending warning threshold.</p><?php endif; ?>
</section>

<section class="setup-card">
    <?php if (!$q['allowed']): ?>
        <div role="alert">
            <p class="bad-text">Finishing cannot start:</p>
            <ul><?php foreach ($q['reasons'] as $reason): ?><li><?= $e($reason) ?></li><?php endforeach; ?></ul>
        </div>
        <p><a href="<?= $e($url('/admin/setup')) ?>">Check provider setup</a></p>
    <?php else: ?>
        <form method="post" action="<?= $e($base) ?>" class="stack" data-once>
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="plan" value="<?= $e($q['token']) ?>">
            <input type="hidden" name="audio" value="<?= $e($plan['audio']) ?>">
            <input type="hidden" name="art" value="<?= $e($plan['art']) ?>">
            <label class="check"><input type="checkbox" name="confirm" value="1" required> <span><?= $q['max_micros'] === 0 ? 'Finish this episode without new spending' : 'Spend up to ' . $e($up($q['max_micros'])) . ' to finish this episode' ?><?= $plan['audio'] === 'unmastered' ? ', using unmastered audio' : '' ?></span></label>
            <button type="submit">Confirm and start</button>
        </form>
    <?php endif; ?>
</section>
<p><a href="<?= $e($url('/admin/runs/' . $run['public_id'])) ?>">Back to the run inspector</a></p>
