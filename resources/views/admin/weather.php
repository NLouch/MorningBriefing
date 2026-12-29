<?php
use MorningBrief\Infrastructure\Adapters\MetOfficeForecast;
$v = static fn (string $k): string => (string) ($old !== [] ? ($old[$k] ?? '') : ($weather[$k] ?? ''));
$enabled = $old !== [] ? !empty($old['enabled']) : !empty($weather['enabled']);
$hasKey = in_array($credential['source'], ['stored', 'config'], true);
?>
<h1>Weather</h1>
<?php include __DIR__ . '/settings-notice.php'; ?>
<p class="<?= $active ? 'ok-text' : 'muted-admin' ?>"><?= $active ? 'Weather is on. New live drafts include a short forecast before the sign-off.' : 'Weather is off. It is only added once it is turned on with a Met Office key and a location.' ?></p>
<div class="setup-grid">
<section class="setup-card">
    <h2>Location</h2>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label>Place name <input name="place" maxlength="80" value="<?= $e($v('place')) ?>" placeholder="London"></label>
        <div class="field-row">
            <label>Latitude <input name="latitude" inputmode="decimal" value="<?= $e($v('latitude')) ?>" placeholder="51.5072"></label>
            <label>Longitude <input name="longitude" inputmode="decimal" value="<?= $e($v('longitude')) ?>" placeholder="-0.1276"></label>
        </div>
        <p class="muted-admin">Use decimal degrees. West of Greenwich is negative.</p>
        <label class="check"><input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>> <span>Include weather in new live drafts</span></label>
        <button type="submit">Save weather</button>
    </form>
</section>
<section class="setup-card">
    <h2>Met Office</h2>
    <p><?= $e(MetOfficeForecast::PRODUCT) ?></p>
    <p><?= $e(MetOfficeForecast::PLAN) ?></p>
    <p class="<?= $hasKey ? 'ok-text' : 'bad-text' ?>"><?= $hasKey ? 'API key saved.' : ($credential['source'] === 'unreadable' ? 'The saved API key cannot be read. Save it again.' : 'No API key saved yet.') ?></p>
    <p><a href="<?= $e($url('/admin/setup?step=credentials')) ?>"><?= $hasKey ? 'Manage the API key' : 'Add the API key in provider setup' ?></a></p>
    <ol>
        <li>Sign in to <a href="https://datahub.metoffice.gov.uk/" target="_blank" rel="noopener noreferrer">Met Office Weather DataHub</a>.</li>
        <li>Subscribe to the free Global Spot plan under Site-specific forecasts.</li>
        <li>Copy the API key from your subscriptions and save it in provider setup.</li>
    </ol>
    <p class="muted-admin">If a forecast cannot be fetched, the weather segment is left out of that episode. <?= $e(MetOfficeForecast::ATTRIBUTION) ?>.</p>
</section>
</div>
