<?php
use MorningBrief\Domain\Research\LiveDraftContent;
use MorningBrief\Http\AdminUi;
$v = static fn (string $k): string => (string) ($old[$k] ?? $format[$k] ?? $defaults[$k] ?? '');
?>
<?php $head = ['stopwatch', 'Format', 'Shape the length, pace and tone of each episode.']; include __DIR__ . '/page-header.php'; ?>
<?php include __DIR__ . '/settings-notice.php'; ?>
<p class="alert alert-info info-note">Changes apply to the next live draft and review audio you confirm.</p>
<form method="post" class="form-layout">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <section class="card setup-card">
        <h2><?= AdminUi::icon('clock') ?> Length</h2>
        <p class="card-hint">How long an episode should run. Selection fills this time with stories.</p>
        <div class="row g-3">
            <label class="col-md-4">Target minutes <input class="form-control" type="number" name="target_minutes" min="3" max="40" required value="<?= $e($v('target_minutes')) ?>"><small class="form-text">The length the script aims for.</small></label>
            <label class="col-md-4">Minimum minutes <input class="form-control" type="number" name="min_minutes" min="1" max="40" required value="<?= $e($v('min_minutes')) ?>"><small class="form-text">Shorter episodes are flagged in checks.</small></label>
            <label class="col-md-4">Maximum minutes <input class="form-control" type="number" name="max_minutes" min="3" max="60" required value="<?= $e($v('max_minutes')) ?>"><small class="form-text">The upper limit for an episode.</small></label>
        </div>
    </section>
    <section class="card setup-card">
        <h2><?= AdminUi::icon('wave-square') ?> Pace</h2>
        <p class="card-hint">How quickly the programme moves from one line to the next.</p>
        <div class="row g-3">
            <label class="col-md-6">Pace (words per minute) <input class="form-control" type="number" name="words_per_minute" min="100" max="200" required value="<?= $e($v('words_per_minute')) ?>"><small class="form-text">Used to turn minutes into a word count. Around 150 is natural speech.</small></label>
            <label class="col-md-6">Gap between lines (seconds) <input class="form-control" type="number" name="segment_gap_seconds" min="0" max="2" step="0.05" required value="<?= $e($v('segment_gap_seconds')) ?>"><small class="form-text">A short pause between presenter turns.</small></label>
        </div>
    </section>
    <section class="card setup-card">
        <h2><?= AdminUi::icon('comments') ?> Style</h2>
        <p class="card-hint">The voice and personality of the script.</p>
        <div class="row g-3">
            <label class="col-md-6">Tone
                <select class="form-select" name="tone">
                    <?php foreach (LiveDraftContent::TONES as $k => $label): ?><option value="<?= $e($k) ?>" <?= $v('tone') === $k ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                </select>
                <small class="form-text">The overall feel of the presenters.</small>
            </label>
            <label class="col-md-6">Humour
                <select class="form-select" name="humour">
                    <?php foreach (LiveDraftContent::HUMOUR as $k => $label): ?><option value="<?= $e($k) ?>" <?= $v('humour') === $k ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                </select>
                <small class="form-text">How much lightness to allow between stories.</small>
            </label>
        </div>
    </section>
    <div class="form-actions"><button class="btn btn-primary btn-lg" type="submit"><?= AdminUi::icon('check') ?> Save format</button></div>
</form>
<details class="card setup-card danger-zone">
    <summary>Reset to defaults</summary>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="reset">
        <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Restore the default format</span></label>
        <button type="submit" class="btn btn-outline-danger">Reset format</button>
    </form>
</details>
