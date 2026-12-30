<?php
use MorningBrief\Application\ProviderProbe;
use MorningBrief\Application\SetupController;
use MorningBrief\Application\SetupService;
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Setup\Providers;
use MorningBrief\Http\AdminUi;

$gbp = static fn (int $m): string => '£' . Money::exactGbp($m);
$stepUrl = static fn (string $s): string => $url('/admin/setup?step=' . $s);
$hidden = static fn (string $action): string => '<input type="hidden" name="_csrf" value="' . $e($csrf) . '"><input type="hidden" name="step" value="' . $e($step) . '"><input type="hidden" name="action" value="' . $e($action) . '">';
$was = static fn (string $action, string $name, string $current, ?string $role = null): string => ($old['action'] ?? '') === $action && ($role === null || ($old['role'] ?? '') === $role) ? (string) ($old[$name] ?? $current) : $current;
$keys = array_keys(SetupController::STEPS);
$next = $keys[array_search($step, $keys, true) + 1] ?? null;
?>
<?php $head = ['plug', 'Provider setup', 'Connect the services that research, voice and finish your episodes.']; include __DIR__ . '/page-header.php'; ?>
<p class="alert alert-warning notice-admin">Setting up providers here does not start any paid calls. Paid OpenAI research, scripting and cover art, ElevenLabs audio and CloudConvert mastering run only when you confirm them on a live-feed run. Fixture runs stay unpaid and are never published.</p>
<nav class="setup-steps" aria-label="Setup steps">
    <?php foreach (SetupController::STEPS as $key => $label): [$num, $name] = str_contains($label, '. ') ? explode('. ', $label, 2) : ['', $label]; ?>
        <a href="<?= $e($stepUrl($key)) ?>"<?= $key === $step ? ' aria-current="step"' : '' ?>><span class="step-num"><?= $num !== '' ? $e($num) . '<span class="visually-hidden">.</span>' : AdminUi::icon('list') ?></span> <?= $e($name) ?></a>
    <?php endforeach; ?>
</nav>
<?php if (!empty($notice)): ?><p class="alert alert-success setup-ok" role="status" data-toast><?= $e($notice) ?></p><?php endif; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php endif; ?>

<?php if ($step === 'overview'): ?>
    <div class="card action-card"><p class="mb-0">Work through the steps to prepare paid research, writing and voices. Each card shows what is configured and what is still missing.</p><a class="btn btn-primary" href="<?= $e($stepUrl('credentials')) ?>">Start setup</a></div>
    <?php include __DIR__ . '/setup-status.php'; ?>

<?php elseif ($step === 'credentials'): ?>
    <h2>Credentials</h2>
    <?php if ($store_problem !== null): ?>
        <div class="card panel setup-card">
            <p><strong>Saving credentials here is off.</strong> <?= $e($store_problem) ?></p>
            <?php if ($store_source === 'file'): ?>
                <p>The server creates this key automatically during a staging deploy or <code>php bin/migrate.php</code>. If credentials were saved before and the key is lost, restore the file, or remove those saved credentials below and run <code>php bin/migrate.php</code> again.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <p>Credentials are encrypted on the server and never shown again. Leave any provider you do not use empty.</p>
        <?php if ($store_source === 'file'): ?>
            <p class="muted-admin">The encryption key is kept in the private file <code>config/credentials.key</code> on the server, outside the public web folder. You can copy that file somewhere safe. Backups do not include it.</p>
        <?php else: ?>
            <p class="muted-admin">The encryption key comes from the server configuration.</p>
        <?php endif; ?>
    <?php endif; ?>
    <div class="setup-grid">
    <?php
    $credentials = [];
    foreach ($overview as $role) {
        $credentials += $role['credentials'];
    }
    foreach ($credentials as $name => $c): ?>
        <section class="card setup-card" id="credential-<?= $e($name) ?>">
            <div class="card-title-row"><h3><i class="fa-solid fa-key" aria-hidden="true"></i> <?= $e($c['label']) ?></h3><?= AdminUi::badge(in_array($c['source'], ['config', 'stored'], true) ? 'ok' : ($c['source'] === 'unreadable' ? 'failed' : 'off'), in_array($c['source'], ['config', 'stored'], true) ? 'Set' : ($c['source'] === 'unreadable' ? 'Unreadable' : 'Empty')) ?></div>
            <?php if ($name === 'openai'): ?><p class="muted-admin">Used for research, script and images.</p><?php endif; ?>
            <?php if ($name === 'cloudconvert'): ?><p class="muted-admin">Create a free account at cloudconvert.com, then make an API key under Dashboard, API keys with the task.read, task.write and user.read scopes.</p><?php endif; ?>
            <?php if ($name === 'metoffice'): ?><p class="muted-admin">Subscribe to the free Global Spot plan on Met Office Weather DataHub and paste the API key it gives you. Then set the location on the <a href="<?= $e($url('/admin/weather')) ?>">Weather page</a>.</p><?php endif; ?>
            <?php if ($name === 'elevenlabs'): ?><p class="muted-admin">If the key has restricted access, allow Text to Speech and Voices read. Models read is optional, and leave IP allowlisting off.</p><?php endif; ?>
            <p class="<?= in_array($c['source'], ['config', 'stored'], true) ? 'ok-text' : 'muted-admin' ?>">
                <?= match ($c['source']) {
                    'config' => 'Set in the server configuration.',
                    'stored' => 'Saved and encrypted · ' . $e(substr((string) $c['saved_at'], 0, 16)) . ' UTC',
                    'unreadable' => 'Saved, but it cannot be decrypted with the current server key. Replace it.',
                    default => 'Not set.',
                } ?>
            </p>
            <?php if ($c['source'] !== 'config' && $store_problem === null): ?>
                <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="stack" autocomplete="off">
                    <?= $hidden('save_credential') ?>
                    <input type="hidden" name="name" value="<?= $e($name) ?>">
                    <label><?= $c['saved_at'] !== null ? 'New value' : 'Value' ?>
                        <input class="form-control" type="password" name="credential" required maxlength="8000" autocomplete="new-password" spellcheck="false">
                    <small class="form-text">Paste the key exactly as your provider shows it.</small></label>
                    <button class="btn btn-primary" type="submit"><?= $c['saved_at'] !== null ? 'Replace' : 'Save' ?></button>
                </form>
            <?php endif; ?>
            <?php if ($c['saved_at'] !== null): ?>
                <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="stack">
                    <?= $hidden('remove_credential') ?>
                    <input type="hidden" name="name" value="<?= $e($name) ?>">
                    <label class="check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span>Remove the saved <?= $e($c['label']) ?></span></label>
                    <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                </form>
            <?php endif; ?>
            <p class="muted-admin setup-hint">Server setting: <code><?= $e($c['env']) ?></code> or <code>providers.<?= $e($c['adapter']) ?>.<?= $e($c['field']) ?></code></p>
        </section>
    <?php endforeach; ?>
    </div>

<?php elseif ($step === 'models'): ?>
    <h2>Models and connection settings</h2>
    <p>Enter the model IDs your provider account supports. The suggestions are examples; any model ID from the provider's documentation can be used.</p>
    <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="form-layout setup-form">
        <?= $hidden('save_models') ?>
        <fieldset class="card setup-card">
            <legend><i class="fa-solid fa-microchip" aria-hidden="true"></i> Models</legend>
            <div class="field-grid">
            <?php foreach (Providers::SUGGESTED_MODELS as $role => $suggestions): ?>
                <label><?= $e(Providers::ROLES[$role]['label']) ?> model ID
                    <input class="form-control" name="<?= $e($role) ?>" list="models-<?= $e($role) ?>" maxlength="80" value="<?= $e($was('save_models', $role, $overview[$role]['model'])) ?>" autocomplete="off">
                <small class="form-text">Choose a suggestion or type a model ID.</small></label>
                <datalist id="models-<?= $e($role) ?>"><?php foreach ($suggestions as $s): ?><option value="<?= $e($s) ?>"></option><?php endforeach; ?></datalist>
            <?php endforeach; ?>
            </div>
        </fieldset>
        <fieldset class="card setup-card">
            <legend><i class="fa-solid fa-sliders" aria-hidden="true"></i> Audio assembly</legend>
            <div class="field-grid">
            <label>CloudConvert region
                <select class="form-select" name="region">
                    <?php foreach (['eu-central' => 'EU Central', 'us-east' => 'US East', 'global' => 'Global'] as $v => $l): ?>
                        <option value="<?= $e($v) ?>" <?= $assembler['region'] === $v ? 'selected' : '' ?>><?= $e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            <small class="form-text">Where your audio is processed.</small></label>
            </div>
        </fieldset>
        <fieldset class="card setup-card">
            <legend><i class="fa-solid fa-envelope" aria-hidden="true"></i> SMTP notifications</legend>
            <div class="field-grid">
            <label>SMTP host <input class="form-control" name="smtp_host" value="<?= $e($was('save_models', 'smtp_host', $smtp['host'])) ?>" maxlength="255"><small class="form-text">Your mail provider's server address.</small></label>
            <label>Port
                <select class="form-select" name="smtp_port">
                    <?php foreach (['587' => '587 (STARTTLS)', '465' => '465 (TLS)'] as $v => $l): ?>
                        <option value="<?= $v ?>" <?= (string) $smtp['port'] === (string) $v ? 'selected' : '' ?>><?= $e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            <small class="form-text">Match the port your mail provider gives.</small></label>
            <label>Username <input class="form-control" name="smtp_username" value="<?= $e($was('save_models', 'smtp_username', $smtp['username'])) ?>" maxlength="255" autocomplete="off"><small class="form-text">The account used to sign in to the mail server.</small></label>
            <label>Sender address <input class="form-control" type="email" name="smtp_from" value="<?= $e($was('save_models', 'smtp_from', $smtp['from'])) ?>" maxlength="255"><small class="form-text">The address emails come from.</small></label>
            <label>Recipient address <input class="form-control" type="email" name="smtp_to" value="<?= $e($was('save_models', 'smtp_to', $smtp['to'])) ?>" maxlength="255"><small class="form-text">Where notifications are delivered.</small></label>
            </div>
        </fieldset>
        <div class="form-actions"><button class="btn btn-primary btn-lg" type="submit">Save provider settings</button></div>
    </form>

<?php elseif ($step === 'voices'): ?>
    <?php
    $catalog = $voice_catalog ?? ['ok' => false, 'voices' => [], 'message' => null, 'cached' => false, 'fetched_at' => null, 'fallback' => true];
    $listed = [];
    foreach ($catalog['voices'] as $choice) {
        $listed[$choice['id']] = $choice;
    }
    ?>
    <h2>Presenter voices</h2>
    <p>Choose a voice from your ElevenLabs account for each presenter. You can hear a short sample of both voices from a finished live draft. Listing voices does not use credits.</p>
    <?php if (!empty($catalog['message'])): ?>
        <p class="alert alert-warning" role="status"><?= $e((string) $catalog['message']) ?></p>
    <?php elseif (!empty($catalog['ok'])): ?>
        <p class="muted-admin"><?= count($catalog['voices']) ?> voice<?= count($catalog['voices']) === 1 ? '' : 's' ?> loaded<?= !empty($catalog['cached']) ? ' from a recent list' : '' ?><?= !empty($catalog['fetched_at']) ? ' · ' . $e(substr((string) $catalog['fetched_at'], 0, 16)) . ' UTC' : '' ?>.</p>
    <?php endif; ?>
    <?php if (in_array($overview['tts']['credentials']['elevenlabs']['source'] ?? '', ['config', 'stored'], true)): ?>
        <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="voice-refresh">
            <?= $hidden('refresh_voices') ?>
            <button class="btn btn-outline-secondary" type="submit">Refresh voices</button>
        </form>
    <?php endif; ?>
    <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="form-layout setup-wide">
        <?= $hidden('save_voices') ?>
        <div class="setup-grid setup-grid-wide">
        <?php foreach ($voices as $slot => $v):
            $savedId = $was('save_voices', 'voice_id_' . $slot, (string) ($v['external_voice_id'] ?? ''));
            $savedName = $was('save_voices', 'voice_name_' . $slot, (string) ($v['name'] ?? ''));
            $missing = $savedId !== '' && !empty($catalog['ok']) && !isset($listed[$savedId]);
            $picked = $listed[$savedId] ?? null;
            if ($savedName === '' && $picked !== null) {
                $savedName = $picked['name'];
            }
            ?>
            <fieldset class="card setup-card voice-picker" data-voice-picker>
                <legend><i class="fa-solid fa-headphones" aria-hidden="true"></i> Presenter <?= $e($slot) ?></legend>
                <?php if (!empty($catalog['ok'])): ?>
                    <label>Voice
                        <select class="form-select" name="voice_id_<?= $e($slot) ?>" data-voice-select>
                            <option value="">Choose a voice</option>
                            <?php if ($missing): ?>
                                <option value="<?= $e($savedId) ?>" selected data-voice-name="<?= $e($savedName) ?>">Saved voice, not in this account (<?= $e($savedId) ?>)</option>
                            <?php endif; ?>
                            <?php foreach ($catalog['voices'] as $choice): ?>
                                <option value="<?= $e($choice['id']) ?>" data-voice-name="<?= $e($choice['name']) ?>" data-voice-detail="<?= $e($choice['detail']) ?>" <?= !$missing && $savedId === $choice['id'] ? 'selected' : '' ?>><?= $e($choice['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <small class="form-text">Names, categories and labels come from your ElevenLabs account.</small></label>
                    <p class="voice-meta muted-admin" data-voice-meta><?= $e($missing ? 'This saved voice is no longer in the ElevenLabs account.' : (string) ($picked['detail'] ?? '')) ?></p>
                    <?php if ($missing): ?>
                        <p class="alert alert-warning" role="status">The saved voice is no longer in this ElevenLabs account. Saved ID: <code><?= $e($savedId) ?></code></p>
                    <?php elseif ($savedId !== ''): ?>
                        <p class="muted-admin">Saved ID: <code><?= $e($savedId) ?></code></p>
                    <?php endif; ?>
                    <label>Or paste a voice ID <input class="form-control" name="voice_id_manual_<?= $e($slot) ?>" maxlength="80" value="<?= $e($was('save_voices', 'voice_id_manual_' . $slot, '')) ?>" autocomplete="off"><small class="form-text">Use this if the voice is missing from the list. A pasted ID is saved instead of the picker choice.</small></label>
                <?php else: ?>
                    <label>Voice ID <input class="form-control" name="voice_id_<?= $e($slot) ?>" maxlength="80" value="<?= $e($savedId) ?>" autocomplete="off"><small class="form-text">Paste the ID from your ElevenLabs voice library. Listing needs a saved key with Voices read.</small></label>
                    <?php if ($savedId !== ''): ?><p class="muted-admin">Saved ID: <code><?= $e($savedId) ?></code></p><?php endif; ?>
                <?php endif; ?>
                <label>Display name <input class="form-control" name="voice_name_<?= $e($slot) ?>" maxlength="80" value="<?= $e($savedName) ?>" data-voice-display><small class="form-text">A friendly name for this voice. It starts from the chosen voice name and you can edit it.</small></label>
                <label>Accent <input class="form-control" name="accent_<?= $e($slot) ?>" maxlength="40" value="<?= $e((string) ($v['accent'] ?? 'British')) ?>"><small class="form-text">A note for your own reference.</small></label>
                <label class="check"><input class="form-check-input" type="checkbox" name="authorised_<?= $e($slot) ?>" value="1" <?= !empty($v['authorised']) ? 'checked' : '' ?>> <span>I am authorised to use this voice</span></label>
                <?php if ($v !== null): ?><p class="muted-admin">Check status: <?= AdminUi::badge((string) $v['validation_status']) ?></p><?php endif; ?>
            </fieldset>
        <?php endforeach; ?>
        </div>
        <div class="form-actions"><button class="btn btn-primary btn-lg" type="submit">Save voices</button></div>
    </form>

<?php elseif ($step === 'budget'): ?>
    <h2>Budget</h2>
    <p>Both limits are required. Without them no paid call is allowed. Limits count money already spent and money reserved for calls in progress.</p>
    <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="card stack setup-card">
        <?= $hidden('save_budget') ?>
        <div class="field-grid">
        <label>Monthly limit (£) <input class="form-control" name="monthly" inputmode="decimal" value="<?= $e($was('save_budget', 'monthly', $budgets['monthly']['limit'] === null ? '' : Money::exactGbp($budgets['monthly']['limit']))) ?>"><small class="form-text">The most that can be spent in a calendar month.</small></label>
        <label>Per-run limit (£) <input class="form-control" name="run" inputmode="decimal" value="<?= $e($was('save_budget', 'run', $budgets['run']['limit'] === null ? '' : Money::exactGbp($budgets['run']['limit']))) ?>"><small class="form-text">The most a single episode can cost.</small></label>
        <label>Warning threshold (%) <input class="form-control" name="warning" type="number" min="1" max="100" required value="<?= (int) $budgets['monthly']['warning_pct'] ?>"><small class="form-text">You are warned when spending reaches this share.</small></label>
        </div>
        <button class="btn btn-primary" type="submit">Save limits</button>
    </form>
    <h2>Estimated pricing</h2>
    <p>Copy prices from each provider's current price list, converted to pounds. Each estimate adds <?= SetupService::HEADROOM_PCT ?>% headroom. A provider without a price for its chosen model cannot make paid calls. For research, script and voices, enter the amount for a whole episode. Live drafts reserve for each request based on its actual size.</p>
    <div class="setup-grid">
    <?php foreach (Providers::ROLES as $role => $def): if (!$def['paid']) { continue; } $o = $overview[$role]; $p = $o['price']; ?>
        <section class="card setup-card" id="price-<?= $e($role) ?>">
            <div class="card-title-row"><h3><?= $e($def['label']) ?></h3><?= AdminUi::badge($p ? 'ok' : 'off', $p ? 'Priced' : 'No price') ?></div>
            <?php if ($o['has_model'] && $o['model'] === ''): ?>
                <p class="muted-admin">Choose a model first on the <a href="<?= $e($stepUrl('models')) ?>">Models step</a>.</p>
            <?php else: ?>
                <?php if ($o['has_model']): ?><p class="muted-admin">Model <code><?= $e($o['model']) ?></code></p><?php endif; ?>
                <?php if ($role === 'cloudconvert'): ?><p class="muted-admin">CloudConvert sells 1,000 credits for about £13. Finishing reserves about 3 credits per episode. Enter a price even on the free plan so the budget check can run.</p><?php endif; ?>
                <?php if ($role === 'image'): ?><p class="muted-admin">Each episode asks for one 1024×1024 medium-quality image.</p><?php endif; ?>
                <p class="<?= $p ? 'ok-text' : 'muted-admin' ?>"><?= $p ? 'About ' . $e($gbp((int) $p['estimate_micros'])) . ' per call' : 'No price set.' ?></p>
                <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="stack">
                    <?= $hidden('save_price') ?>
                    <input type="hidden" name="role" value="<?= $e($role) ?>">
                    <div class="field-row"><label>Price (£) <input class="form-control" name="amount" inputmode="decimal" required value="<?= $e($was('save_price', 'amount', $p ? Money::exactGbp((int) $p['per_unit_micros']) : '', $role)) ?>"><small class="form-text">The price in pounds for the quantity below.</small></label>
                    <label>per number of <?= $e($def['unit']) ?> <input class="form-control" name="quantity" type="number" min="1" max="10000000" required value="<?= (int) ($p['quantity'] ?? $def['quantity']) ?>"><small class="form-text">How many units that price buys.</small></label></div>
                    <label>Estimated <?= $e($def['unit']) ?> per call <input class="form-control" name="units" type="number" min="1" max="10000000" required value="<?= $p ? (int) $p['estimated_units'] : ($def['quantity'] === 1 || $def['meter'] === 'searches' ? '1' : '') ?>"><small class="form-text">How many units one episode typically uses.</small></label>
                    <label>Source note <input class="form-control" name="note" maxlength="255" value="<?= $e((string) ($p['source_note'] ?? '')) ?>"><small class="form-text">Optional: where this price came from.</small></label>
                    <button class="btn btn-primary" type="submit">Save price</button>
                </form>
                <?php if ($p): ?>
                    <form method="post" action="<?= $e($url('/admin/setup')) ?>">
                        <?= $hidden('clear_price') ?>
                        <input type="hidden" name="role" value="<?= $e($role) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger">Clear price</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    </div>

<?php else: ?>
    <h2>Review</h2>
    <p>This is a dry run of the paid-call check. Nothing is charged. Connection tests run only when you press a test button.</p>
    <?php
    $total = 0;
    foreach ($gates as $g) { $total += (int) ($g['estimate_micros'] ?? 0); }
    ?>
    <section class="card setup-card review-summary">
        <p>Monthly limit: <?= $budgets['monthly']['limit'] === null ? 'not set' : $e($gbp($budgets['monthly']['limit'])) ?> · used this month <?= $e(Money::gbpFromMicros($spend['committed'] + $spend['reserved'])) ?></p>
        <p>Per-run limit: <?= $budgets['run']['limit'] === null ? 'not set' : $e($gbp($budgets['run']['limit'])) ?></p>
        <p>One estimated call of each priced provider: <?= $e($gbp($total)) ?></p>
    </section>
    <div class="setup-grid">
    <?php foreach ($overview as $role => $o): $g = $gates[$role] ?? null; ?>
        <section class="card setup-card" id="review-<?= $e($role) ?>">
            <div class="card-title-row"><h3><?= $e($o['label']) ?></h3><?= ($g !== null ? $g['allowed'] : $o['missing'] === []) ? AdminUi::badge('ok', 'Ready') : AdminUi::badge('failed', 'Blocked') ?></div>
            <?php if ($g !== null): ?>
                <?php if ($g['allowed']): ?>
                    <p class="ok-text">Ready: a call of about <?= $e($gbp((int) $g['estimate_micros'])) ?> would pass the check<?= in_array($role, ['research', 'script', 'tts', 'image', 'cloudconvert'], true) ? ' for a confirmed live-feed run' : ' once this paid stage is enabled' ?>.<?= $g['warning'] ? ' This is above your warning threshold.' : '' ?></p>
                <?php else: ?>
                    <p class="bad-text">Would be blocked</p>
                    <ul class="setup-list"><?php foreach ($g['reasons'] as $r): ?><li><?= $e($r) ?></li><?php endforeach; ?></ul>
                <?php endif; ?>
            <?php elseif ($o['missing'] === []): ?>
                <p class="ok-text">Configured.</p>
            <?php else: ?>
                <p class="bad-text">Missing: <?= $e(implode(', ', $o['missing'])) ?></p>
            <?php endif; ?>
            <?php if (isset(ProviderProbe::DESCRIPTIONS[$role])): ?>
                <?php if ($o['check'] !== []): ?>
                    <p class="<?= !empty($o['check']['ok']) ? 'ok-text' : 'bad-text' ?>">Test: <?= $e((string) ($o['check']['message'] ?? '')) ?> <span class="muted-admin"><?= $e(substr((string) $o['checked_at'], 0, 16)) ?> UTC</span></p>
                <?php endif; ?>
                <p class="muted-admin"><?= $e(ProviderProbe::DESCRIPTIONS[$role]) ?></p>
                <form method="post" action="<?= $e($url('/admin/setup')) ?>">
                    <?= $hidden('test') ?>
                    <input type="hidden" name="role" value="<?= $e($role) ?>">
                    <button type="submit" class="btn btn-outline-secondary text-btn">Test connection</button>
                </form>
            <?php else: ?>
                <p class="muted-admin"><?= $e(ProviderProbe::UNTESTED[$role] ?? '') ?></p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($next !== null && $step !== 'overview'): ?>
    <p class="setup-next"><a class="btn btn-outline-primary" href="<?= $e($stepUrl($next)) ?>">Next: <?= $e(SetupController::STEPS[$next]) ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> </a></p>
<?php endif; ?>
