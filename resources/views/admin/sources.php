<?php
    $topicPicker = static function (array $selected) use ($topics, $e): void {
        ?>
        <fieldset class="topic-picker">
            <legend>Topics for this feed</legend>
            <p class="form-text">Stories from this feed count towards the topics you tick.</p>
            <?php foreach ($topics as $topic): ?>
                <label class="check">
                    <input class="form-check-input" type="checkbox" name="topics[]" value="<?= (int) $topic['id'] ?>" <?= in_array((int) $topic['id'], $selected, true) ? 'checked' : '' ?>>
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
<?php $head = ['tower-broadcast', 'Sources', 'The news feeds your programme draws its stories from.']; include __DIR__ . '/page-header.php'; ?>
<p class="alert alert-info info-note">Add an authorised RSS or Atom URL. Preview does not store articles or enable the source. Mapping a feed to an enabled topic lets selection count its stories under that topic.</p>
<?php if (!empty($fixture)): ?>
    <p class="alert alert-warning notice-admin">Fixture mode is on. Fixture runs only read the example.test synthetic feeds. Real feeds are fetched only when you preview one or start a live-feed run.</p>
<?php endif; ?>
<?php if (!empty($error)): ?>
    <p class="alert alert-danger error" role="alert"><?= $e($errors[$error] ?? $error) ?></p>
<?php endif; ?>
<?php if (($saved ?? '') === 'added'): ?><p class="alert alert-success" role="status" data-toast>Source added.</p><?php elseif (($saved ?? '') === 'updated'): ?><p class="alert alert-success" role="status" data-toast>Source updated.</p><?php elseif (($saved ?? '') === 'filter'): ?><p class="alert alert-success" role="status" data-toast>Deal filter saved.</p><?php endif; ?>

<section class="card setup-card">
<h2><i class="fa-solid fa-filter" aria-hidden="true"></i> Filter out anything like deals or adverts</h2>
<p>Some feeds, such as Neowin, mix genuine news with deals, discounts, sponsored posts and adverts. Those items are hard to catch with categories or keyword rules. When this filter is on, a live-feed run asks the research model to classify each candidate from its headline and feed summary before selection. Product launches, reviews, company announcements, and news that a price changed or stayed the same stay in. The filter is off until you turn it on. A manual run shows the estimated cost and waits for you to confirm. An automatic run may classify only when automatic runs are enabled, and only within your budget.</p>
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="save_deal_filter" value="1">
    <label class="check"><input class="form-check-input" type="checkbox" name="deal_filter_enabled" value="1" <?= !empty($deal_filter['enabled']) ? 'checked' : '' ?>> <span>Filter out anything like deals or adverts on every feed that follows this setting</span></label>
    <label>Classification model <input class="form-control" name="deal_filter_model" maxlength="80" value="<?= $e((string) ($deal_filter['model'] ?? '')) ?>" placeholder="<?= $e((string) ($research_model ?: 'research model')) ?>"><small class="form-text">Leave blank to use the research model<?= ($research_model ?? '') !== '' ? ' (' . $e((string) $research_model) . ')' : '' ?>. The estimate uses the research price stored in setup.</small></label>
    <button class="btn btn-primary" type="submit">Save deal filter</button>
</form>
</section>

<div class="row g-4">
<div class="col-xl-7">
<section class="card setup-card h-100">
<h2><i class="fa-solid fa-plus" aria-hidden="true"></i> Add a source</h2>
<form method="post" class="stack source-form">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <div class="field-row"><label>Feed URL <input class="form-control" name="url" type="url" required maxlength="500" placeholder="https://publisher.example/rss.xml"><small class="form-text">A public RSS or Atom address.</small></label>
    <label>Publisher name <input class="form-control" name="publisher" maxlength="120"><small class="form-text">Optional. Defaults to the website name.</small></label></div>
    <?php $topicPicker([]); ?>
    <label>Deal filter <select class="form-select" name="deal_filter"><option value="inherit">Follow the setting above</option><option value="on">Always filter this feed</option><option value="off">Never filter this feed</option></select><small class="form-text">Use Always filter for a feed such as Neowin when the global setting is off.</small></label>
    <label class="check"><input class="form-check-input" type="checkbox" name="enabled" value="1"> <span>Enable this feed now</span></label>
    <button class="btn btn-primary" type="submit">Add source</button>
</form>
</section>
</div>
<div class="col-xl-5 stack-col">
<section class="card setup-card">
<h2><i class="fa-solid fa-eye" aria-hidden="true"></i> Try a feed</h2>
<form method="post" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label>Preview URL <input class="form-control" name="preview_url" type="url" required value="<?= $e((string) ($preview['url'] ?? '')) ?>" placeholder="https://publisher.example/rss.xml"><small class="form-text">Fetches the feed once without saving anything.</small></label>
    <button type="submit" class="btn btn-outline-secondary text-btn">Preview feed</button>
</form>
</section>
<section class="card panel live-start">
    <h2><i class="fa-solid fa-play" aria-hidden="true"></i> Live-feed run</h2>
    <p><?= (int) $live_feed_count ?> real feed<?= (int) $live_feed_count === 1 ? '' : 's' ?> enabled. A live-feed run fetches them and stops after selection.</p>
    <form method="post" action="<?= $e($url('/admin/runs/live')) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button class="btn btn-primary" type="submit">Start live-feed run</button>
    </form>
</section>
</div>
</div>
<?php if (!empty($preview) && !empty($preview['ok'])): ?>
    <section class="card panel feed-preview">
        <h2>Preview</h2>
        <?php if (!empty($preview['fixture'])): ?><p>These items are synthetic fixture material, not news.</p><?php else: ?><p>Live feed: <?= count($preview['items'] ?? []) ?> items found. Nothing was stored.</p><?php endif; ?>
        <?php if (($preview['items'] ?? []) === []): ?>
            <p class="empty empty-state">The feed returned no items.</p>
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
    <p class="empty empty-state">No sources yet.</p>
<?php else: ?>
    <div class="section-title"><h2>Your sources</h2><span class="badge rounded-pill status-badge tone-secondary"><?= count($sources) ?></span></div>
    <ul class="source-list">
        <?php foreach ($sources as $source): ?>
            <?php
                $id = (int) $source['id'];
                $mapped = $source_topics[$id] ?? [];
                $isFixture = \MorningBrief\Domain\Pipeline\FeedMode::isFixtureHost((string) $source['normalized_url']);
                $on = (int) $source['enabled'] === 1;
                $filterMode = (string) ($source['deal_filter'] ?? '');
                $filterLabel = $filterMode === 'on' ? 'always filtered' : ($filterMode === 'off' ? 'never filtered' : (!empty($deal_filter['enabled']) ? 'filtered with the global setting' : 'not filtered'));
            ?>
            <li class="card source-card<?= $on ? ' is-on' : '' ?>" data-source="<?= $id ?>">
                <header>
                    <p class="source-kind <?= $isFixture ? '' : 'is-live' ?>"><?= $isFixture ? 'Fixture feed' : 'Live feed' ?> · <?= $on ? 'enabled' : 'disabled' ?></p>
                    <h2><?= $e((string) ($source['publisher'] ?: $source['host'])) ?></h2>
                    <p class="source-url"><?= $e($source['normalized_url']) ?></p>
                </header>
                <p class="muted-admin">Health <?= \MorningBrief\Http\AdminUi::badge((string) $source['health']) ?> · Last fetch <?= $e(isset($source['last_fetch_at']) ? substr((string) $source['last_fetch_at'], 0, 16) . ' UTC' : 'Never') ?></p>
                <p>Topics: <?= $e($mapped === [] ? 'none mapped' : implode(', ', array_map(static fn (int $t): string => (string) ($topicNames[$t] ?? ''), $mapped))) ?></p>
                <p class="muted-admin">Deal filter: <?= $e($filterLabel) ?></p>
                <div class="page-actions">
                    <form method="post">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="toggle_id" value="<?= $id ?>">
                        <button class="btn btn-sm <?= $on ? 'btn-outline-secondary' : 'btn-primary' ?>" type="submit"><?= $on ? 'Disable' : 'Enable' ?></button>
                    </form>
                    <form method="post">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="preview_url" value="<?= $e($source['normalized_url']) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-secondary text-btn">Test feed</button>
                    </form>
                </div>
                <details class="source-edit">
                    <summary>Edit source</summary>
                    <form method="post" class="stack">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="edit_id" value="<?= $id ?>">
                        <label>Feed URL <input class="form-control" name="url" type="url" required maxlength="500" value="<?= $e($source['normalized_url']) ?>"><small class="form-text">A public RSS or Atom address.</small></label>
                        <label>Publisher name <input class="form-control" name="publisher" maxlength="120" value="<?= $e((string) $source['publisher']) ?>"><small class="form-text">The name shown for this source.</small></label>
                        <?php $topicPicker($mapped); ?>
                        <label>Deal filter <select class="form-select" name="deal_filter"><option value="inherit" <?= $filterMode === '' ? 'selected' : '' ?>>Follow the setting above</option><option value="on" <?= $filterMode === 'on' ? 'selected' : '' ?>>Always filter this feed</option><option value="off" <?= $filterMode === 'off' ? 'selected' : '' ?>>Never filter this feed</option></select></label>
                        <label class="check"><input class="form-check-input" type="checkbox" name="enabled" value="1" <?= $on ? 'checked' : '' ?>> <span>Enabled</span></label>
                        <button class="btn btn-primary" type="submit">Save source</button>
                    </form>
                </details>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
