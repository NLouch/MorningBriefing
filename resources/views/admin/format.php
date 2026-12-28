<h1>Format</h1>
<dl class="defs">
    <dt>Target</dt><dd><?= (int) ($format['target_minutes'] ?? 15) ?> minutes</dd>
    <dt>Range</dt><dd><?= (int) ($format['min_minutes'] ?? 10) ?>–<?= (int) ($format['max_minutes'] ?? 20) ?> minutes</dd>
    <dt>Pace</dt><dd><?= (int) ($format['words_per_minute'] ?? 150) ?> words per minute</dd>
</dl>
