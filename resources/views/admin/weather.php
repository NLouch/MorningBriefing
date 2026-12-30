<?php
use MorningBrief\Infrastructure\Adapters\MetOfficeForecast;
$v = static fn (string $k): string => (string) ($old !== [] ? ($old[$k] ?? '') : ($weather[$k] ?? ''));
$enabled = $old !== [] ? !empty($old['enabled']) : !empty($weather['enabled']);
$hasKey = in_array($credential['source'], ['stored', 'config'], true);
?>
<?php $head = ['cloud-sun', 'Weather', 'Add a short local forecast to each new episode.']; include __DIR__ . '/page-header.php'; ?>
<?php include __DIR__ . '/settings-notice.php'; ?>
<p class="alert <?= $active ? 'alert-success ok-text' : 'alert-secondary' ?>"><?= $active ? 'Weather is on. New live drafts include a short forecast before the sign-off.' : 'Weather is off. It is only added once it is turned on with a Met Office key and a location.' ?></p>
<div class="setup-grid setup-grid-wide">
<section class="card setup-card">
    <h2><i class="fa-solid fa-location-dot" aria-hidden="true"></i> Location</h2>
    <form method="post" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label>Place name <input class="form-control" name="place" maxlength="80" value="<?= $e($v('place')) ?>" placeholder="London"><small class="form-text">How the presenters name your location.</small></label>
        <div class="field-row">
            <label>Latitude <input class="form-control" name="latitude" inputmode="decimal" value="<?= $e($v('latitude')) ?>" placeholder="51.5072"><small class="form-text">For example 51.5072 for London.</small></label>
            <label>Longitude <input class="form-control" name="longitude" inputmode="decimal" value="<?= $e($v('longitude')) ?>" placeholder="-0.1276"><small class="form-text">Negative values are west of Greenwich.</small></label>
        </div>
        <p class="muted-admin small">Use decimal degrees for both coordinates.</p>
        <label class="check check-card"><input class="form-check-input" type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>> <span>Include weather in new live drafts</span></label>
        <button class="btn btn-primary" type="submit">Save weather</button>
    </form>
</section>
<section class="card setup-card">
    <h2><i class="fa-solid fa-cloud-sun-rain" aria-hidden="true"></i> Met Office</h2>
    <p><?= $e(MetOfficeForecast::PRODUCT) ?></p>
    <p><?= $e(MetOfficeForecast::PLAN) ?></p>
    <p class="<?= $hasKey ? 'ok-text' : 'bad-text' ?>"><?= $hasKey ? 'API key saved.' : ($credential['source'] === 'unreadable' ? 'The saved API key cannot be read. Save it again.' : 'No API key saved yet.') ?></p>
    <p><a class="btn btn-sm btn-outline-primary" href="<?= $e($url('/admin/setup?step=credentials')) ?>"><?= $hasKey ? 'Manage the API key' : 'Add the API key in provider setup' ?></a></p>
    <ol>
        <li>Sign in to <a href="https://datahub.metoffice.gov.uk/" target="_blank" rel="noopener noreferrer">Met Office Weather DataHub</a>.</li>
        <li>Subscribe to the free Global Spot plan under Site-specific forecasts.</li>
        <li>Copy the API key from your subscriptions and save it in provider setup.</li>
    </ol>
    <p class="muted-admin">If a forecast cannot be fetched, the weather segment is left out of that episode. <?= $e(MetOfficeForecast::ATTRIBUTION) ?>.</p>
</section>
</div>
