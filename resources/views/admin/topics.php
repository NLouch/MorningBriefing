<?php
use MorningBrief\Http\AdminUi;
$on = count(array_filter($topics, static fn (array $t): bool => (int) $t['enabled'] === 1));
$fields = static function (array $topic, array $terms) use ($e): void { ?>
    <div class="row g-3">
        <label class="col-md-6">Name <input class="form-control" name="name" maxlength="120" value="<?= $e($topic['name'] ?? '') ?>" required><small class="form-text">Shown in the newsroom.</small></label>
        <label class="col-sm-6 col-md-3">Priority
            <select class="form-select" name="priority">
                <?php foreach (['optional', 'preferred', 'essential'] as $priority): ?><option value="<?= $priority ?>" <?= ($topic['priority'] ?? 'optional') === $priority ? 'selected' : '' ?>><?= $priority ?></option><?php endforeach; ?>
            </select>
            <small class="form-text">Higher priority stories rank first.</small>
        </label>
        <label class="col-sm-6 col-md-3">Policy
            <select class="form-select" name="daily_policy">
                <option value="daily" <?= ($topic['daily_policy'] ?? 'daily') === 'daily' ? 'selected' : '' ?>>daily</option>
                <option value="significant" <?= ($topic['daily_policy'] ?? '') === 'significant' ? 'selected' : '' ?>>only significant</option>
            </select>
            <small class="form-text">How often this topic should appear.</small>
        </label>
        <label class="col-12">Include terms <input class="form-control" name="include_terms" value="<?= $e(implode(', ', $terms)) ?>"><small class="form-text">Comma-separated words matched against headlines and excerpts.</small></label>
        <div class="col-12"><label class="check"><input class="form-check-input" type="checkbox" name="enabled" value="1" <?= !isset($topic['id']) || (int) $topic['enabled'] ? 'checked' : '' ?>> <span>Enabled</span></label></div>
    </div>
<?php };
?>
<?php $head = ['tags', 'Topics', 'Choose the subjects your programme covers and how much each matters.']; include __DIR__ . '/page-header.php'; ?>
<p class="alert alert-info info-note">Starting topics are seeded disabled. Enable a topic only when you want it used. Include terms are matched against ingested titles and excerpts.</p>
<details class="card setup-card add-card">
    <summary><?= AdminUi::icon('plus') ?> Add a topic</summary>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="create" value="1">
        <?php $fields([], []); ?>
        <button class="btn btn-primary" type="submit">Add topic</button>
    </form>
</details>
<div class="section-title"><h2>Your topics</h2><?= AdminUi::badge('on', $on . ' of ' . count($topics) . ' enabled') ?></div>
<?php if ($topics === []): ?><p class="empty empty-state">No topics yet.</p><?php endif; ?>
<div class="item-list">
<?php foreach ($topics as $topic): ?>
    <?php
        $terms = [];
        if (!empty($topic['include_terms_json'])) {
            $decoded = json_decode((string) $topic['include_terms_json'], true);
            if (is_array($decoded)) {
                $terms = $decoded;
            }
        }
    ?>
    <details class="card panel topic-card">
        <summary><strong><?= $e($topic['name']) ?></strong> <span class="summary-badges"><?= AdminUi::badge((string) $topic['priority'], null, $topic['priority'] === 'essential' ? 'info' : 'secondary') ?><?= AdminUi::badge((int) $topic['enabled'] ? 'on' : 'off') ?></span></summary>
        <form method="post" class="stack">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="id" value="<?= (int) $topic['id'] ?>">
            <?php $fields($topic, $terms); ?>
            <button class="btn btn-primary" type="submit">Save topic</button>
        </form>
        <div class="studio-actions">
            <form method="post">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="id" value="<?= (int) $topic['id'] ?>">
                <input type="hidden" name="move" value="up">
                <button type="submit" class="btn btn-sm btn-outline-secondary text-btn"><?= AdminUi::icon('arrow-up') ?> Move up</button>
            </form>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="id" value="<?= (int) $topic['id'] ?>">
                <input type="hidden" name="move" value="down">
                <button type="submit" class="btn btn-sm btn-outline-secondary text-btn"><?= AdminUi::icon('arrow-down') ?> Move down</button>
            </form>
        </div>
    </details>
<?php endforeach; ?>
</div>
