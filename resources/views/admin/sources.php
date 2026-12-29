<?php
    $topicPicker = static function (array $selected) use ($topics, $e): void {
        ?>
        <fieldset class="topic-picker">
            <legend>Topics for this feed</legend>
            <?php foreach ($topics as $topic): ?>
                <label class="check">
                    <input type="checkbox" name="topics[]" value="<?= (int) $topic['id'] ?>" <?= in_array((int) $topic['id'], $selected, true) ? 'checked' : '' ?>>
                    <span><?= $e($topic['name']) ?><?= (int) $topic['enabled'] ? '' : ' (topic off)' ?></span>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <?php
    };
    $topicNames = array_column($topics, 'name', 'id');
    $errors = [
        'duplicate' => 'That feed URL is already stored.',
        'invalid' => 'That URL was rejected. Use a public HTTP(S) feed address.',
        'missing' => 'That source no longer exists.',
        'kind' => 'A source cannot switch between a fixture feed and a real feed. Add a new source instead.',
    ];
?>
<h1>Sources</h1>
<p>Add an authorised RSS or Atom URL. Preview does not store articles or enable the source. Mapping a feed to an enabled topic lets selection count its stories under that topic.</p>
<?php if (!empty($fixture)): ?>
    <p class="notice-admin">Fixture mode is on. Fixture runs only read the example.test synthetic feeds. Real feeds are fetched only when you preview one or start a live-feed run.</p>
<?php endif; ?>
<?php if (!empty($error)): ?>
    <p class="error" role="alert"><?= $e($errors[$error] ?? $error) ?></p>
<?php endif; ?>
<?php if (($saved ?? '') === 'added'): ?><p class="notice-admin">Source added.</p><?php elseif (($saved ?? '') === 'updated'): ?><p class="notice-admin">Source updated.</p><?php endif; ?>

<form method="post" class="stack source-form">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label>Feed URL <input name="url" type="url" required maxlength="500" placeholder="https://publisher.example/rss.xml"></label>
    <label>Publisher name <input name="publisher" maxlength="120"></label>
    <?php $topicPicker([]); ?>
    <label class="check"><input type="checkbox" name="enabled" value="1"> <span>Enable this feed now</span></label>
    <button type="submit">Add source</button>
</form>
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label>Preview URL <input name="preview_url" type="url" required value="<?= $e((string) ($preview['url'] ?? '')) ?>"></label>
    <button type="submit" class="text-btn">Preview feed</button>
</form>
<?php if (!empty($preview) && !empty($preview['ok'])): ?>
    <section class="panel feed-preview">
        <h2>Preview</h2>
        <?php if (!empty($preview['fixture'])): ?><p>These items are synthetic fixture material, not news.</p><?php else: ?><p>Live feed: <?= count($preview['items'] ?? []) ?> items found. Nothing was stored.</p><?php endif; ?>
        <?php if (($preview['items'] ?? []) === []): ?>
            <p class="empty">The feed returned no items.</p>
        <?php else: ?>
            <ul class="plain">
                <?php foreach ($preview['items'] as $item): ?>
                    <li><?php if (empty($preview['fixture']) && !empty($item['url'])): ?><a href="<?= $e($item['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($item['title'] ?? '') ?></a><?php else: ?><?= $e($item['title'] ?? '') ?> · <?= $e($item['url'] ?? '') ?><?php endif; ?><?php if (!empty($item['published_at'])): ?> · <?= $e(substr((string) $item['published_at'], 0, 16)) ?><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php if ($sources === []): ?>
    <p class="empty">No sources yet.</p>
<?php else: ?>
    <ul class="source-list">
        <?php foreach ($sources as $source): ?>
            <?php
                $id = (int) $source['id'];
                $mapped = $source_topics[$id] ?? [];
                $isFixture = \MorningBrief\Domain\Pipeline\FeedMode::isFixtureHost((string) $source['normalized_url']);
                $on = (int) $source['enabled'] === 1;
            ?>
            <li class="source-card" data-source="<?= $id ?>">
                <header>
                    <p class="source-kind <?= $isFixture ? '' : 'is-live' ?>"><?= $isFixture ? 'Fixture feed' : 'Live feed' ?> · <?= $on ? 'enabled' : 'disabled' ?></p>
                    <h2><?= $e((string) ($source['publisher'] ?: $source['host'])) ?></h2>
                    <p class="source-url"><?= $e($source['normalized_url']) ?></p>
                </header>
                <p class="muted-admin">Health <?= $e($source['health']) ?> · Last fetch <?= $e(isset($source['last_fetch_at']) ? substr((string) $source['last_fetch_at'], 0, 16) . ' UTC' : 'Never') ?></p>
                <p>Topics: <?= $e($mapped === [] ? 'none mapped' : implode(', ', array_map(static fn (int $t): string => (string) ($topicNames[$t] ?? ''), $mapped))) ?></p>
                <div class="page-actions">
                    <form method="post">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="toggle_id" value="<?= $id ?>">
                        <button type="submit"><?= $on ? 'Disable' : 'Enable' ?></button>
                    </form>
                    <form method="post">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="preview_url" value="<?= $e($source['normalized_url']) ?>">
                        <button type="submit" class="text-btn">Test feed</button>
                    </form>
                </div>
                <details class="source-edit">
                    <summary>Edit source</summary>
                    <form method="post" class="stack">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="edit_id" value="<?= $id ?>">
                        <label>Feed URL <input name="url" type="url" required maxlength="500" value="<?= $e($source['normalized_url']) ?>"></label>
                        <label>Publisher name <input name="publisher" maxlength="120" value="<?= $e((string) $source['publisher']) ?>"></label>
                        <?php $topicPicker($mapped); ?>
                        <label class="check"><input type="checkbox" name="enabled" value="1" <?= $on ? 'checked' : '' ?>> <span>Enabled</span></label>
                        <button type="submit">Save source</button>
                    </form>
                </details>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<section class="panel live-start">
    <h2>Live-feed run</h2>
    <p><?= (int) $live_feed_count ?> real feed<?= (int) $live_feed_count === 1 ? '' : 's' ?> enabled. A live-feed run fetches them and stops after selection.</p>
    <form method="post" action="<?= $e($url('/admin/runs/live')) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button type="submit">Start live-feed run</button>
    </form>
</section>
