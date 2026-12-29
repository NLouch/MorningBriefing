<?php
use MorningBrief\Domain\Research\LiveDraftContent;
$v = static fn (string $k): string => (string) ($old[$k] ?? $format[$k] ?? $defaults[$k] ?? '');
?>
<h1>Format</h1>
<?php include __DIR__ . '/settings-notice.php'; ?>
<p>Changes apply to the next live draft and review audio you confirm.</p>
<section class="setup-card">
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <div class="field-row">
        <label>Target minutes <input type="number" name="target_minutes" min="3" max="40" required value="<?= $e($v('target_minutes')) ?>"></label>
        <label>Minimum minutes <input type="number" name="min_minutes" min="1" max="40" required value="<?= $e($v('min_minutes')) ?>"></label>
        <label>Maximum minutes <input type="number" name="max_minutes" min="3" max="60" required value="<?= $e($v('max_minutes')) ?>"></label>
    </div>
    <div class="field-row">
        <label>Pace (words per minute) <input type="number" name="words_per_minute" min="100" max="200" required value="<?= $e($v('words_per_minute')) ?>"></label>
        <label>Gap between lines (seconds) <input type="number" name="segment_gap_seconds" min="0" max="2" step="0.05" required value="<?= $e($v('segment_gap_seconds')) ?>"></label>
    </div>
    <label>Tone
        <select name="tone">
            <?php foreach (LiveDraftContent::TONES as $k => $label): ?><option value="<?= $e($k) ?>" <?= $v('tone') === $k ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
        </select>
    </label>
    <label>Humour
        <select name="humour">
            <?php foreach (LiveDraftContent::HUMOUR as $k => $label): ?><option value="<?= $e($k) ?>" <?= $v('humour') === $k ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
        </select>
    </label>
    <button type="submit">Save format</button>
</form>
</section>
<details class="setup-card">
    <summary>Reset to defaults</summary>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="reset">
        <label class="check"><input type="checkbox" name="confirm" value="1" required> <span>Restore the default format</span></label>
        <button type="submit" class="text-btn">Reset format</button>
    </form>
</details>
