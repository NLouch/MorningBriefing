<h1>Topics</h1>
<p>Starting topics are seeded disabled. Enable a topic only when you want it used.</p>
<table class="data">
    <thead><tr><th>Topic</th><th>Priority</th><th>Enabled</th></tr></thead>
    <tbody>
    <?php foreach ($topics as $topic): ?>
        <tr>
            <td><?= $e($topic['name']) ?></td>
            <td><?= $e($topic['priority']) ?></td>
            <td>
                <form method="post">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="id" value="<?= (int) $topic['id'] ?>">
                    <label><input type="checkbox" name="enabled" value="1" <?= (int) $topic['enabled'] ? 'checked' : '' ?>> Enabled</label>
                    <button type="submit">Save</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
