<h1>Topics</h1>
<p>Starting topics are seeded disabled. Enable a topic only when you want it used. Include terms are matched against ingested titles and excerpts.</p>
<details class="setup-card">
    <summary>Add a topic</summary>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="create" value="1">
        <label>Name <input name="name" maxlength="120" required></label>
        <label>Priority
            <select name="priority">
                <?php foreach (['optional', 'preferred', 'essential'] as $priority): ?><option value="<?= $priority ?>"><?= $priority ?></option><?php endforeach; ?>
            </select>
        </label>
        <label>Policy
            <select name="daily_policy"><option value="daily">daily</option><option value="significant">only significant</option></select>
        </label>
        <label>Include terms <input name="include_terms"></label>
        <label class="check"><input type="checkbox" name="enabled" value="1" checked> <span>Enabled</span></label>
        <button type="submit">Add topic</button>
    </form>
</details>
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
    <section class="panel topic-card">
        <form method="post" class="stack">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="id" value="<?= (int) $topic['id'] ?>">
            <label>Name <input name="name" value="<?= $e($topic['name']) ?>" required></label>
            <label>Priority
                <select name="priority">
                    <?php foreach (['essential', 'preferred', 'optional'] as $priority): ?>
                        <option value="<?= $e($priority) ?>" <?= $topic['priority'] === $priority ? 'selected' : '' ?>><?= $e($priority) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Policy
                <select name="daily_policy">
                    <option value="daily" <?= $topic['daily_policy'] === 'daily' ? 'selected' : '' ?>>daily</option>
                    <option value="significant" <?= $topic['daily_policy'] === 'significant' ? 'selected' : '' ?>>only significant</option>
                </select>
            </label>
            <label>Include terms <input name="include_terms" value="<?= $e(implode(', ', $terms)) ?>"></label>
            <label><input type="checkbox" name="enabled" value="1" <?= (int) $topic['enabled'] ? 'checked' : '' ?>> Enabled</label>
            <button type="submit">Save topic</button>
        </form>
        <div class="studio-actions">
            <form method="post">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="id" value="<?= (int) $topic['id'] ?>">
                <input type="hidden" name="move" value="up">
                <button type="submit" class="text-btn">Move up</button>
            </form>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="id" value="<?= (int) $topic['id'] ?>">
                <input type="hidden" name="move" value="down">
                <button type="submit" class="text-btn">Move down</button>
            </form>
        </div>
    </section>
<?php endforeach; ?>
