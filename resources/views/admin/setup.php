<?php
use MorningBrief\Application\ProviderProbe;
use MorningBrief\Application\SetupController;
use MorningBrief\Application\SetupService;
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Setup\Providers;

$gbp = static fn (int $m): string => '£' . Money::exactGbp($m);
$stepUrl = static fn (string $s): string => $url('/admin/setup?step=' . $s);
$hidden = static fn (string $action): string => '<input type="hidden" name="_csrf" value="' . $e($csrf) . '"><input type="hidden" name="step" value="' . $e($step) . '"><input type="hidden" name="action" value="' . $e($action) . '">';
$was = static fn (string $action, string $name, string $current, ?string $role = null): string => ($old['action'] ?? '') === $action && ($role === null || ($old['role'] ?? '') === $role) ? (string) ($old[$name] ?? $current) : $current;
$keys = array_keys(SetupController::STEPS);
$next = $keys[array_search($step, $keys, true) + 1] ?? null;
?>
<h1>Provider setup</h1>
<p class="notice-admin">Setting up providers here does not start any paid calls. Paid OpenAI research, scripting and cover art, ElevenLabs audio and CloudConvert mastering run only when you confirm them on a live-feed run. Fixture runs stay unpaid and are never published.</p>
<nav class="setup-steps" aria-label="Setup steps">
    <?php foreach (SetupController::STEPS as $key => $label): ?>
        <a href="<?= $e($stepUrl($key)) ?>"<?= $key === $step ? ' aria-current="step"' : '' ?>><?= $e($label) ?></a>
    <?php endforeach; ?>
</nav>
<?php if (!empty($notice)): ?><p class="setup-ok" role="status"><?= $e($notice) ?></p><?php endif; ?>
<?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>

<?php if ($step === 'overview'): ?>
    <p>Work through the steps to prepare paid research, writing and voices. Each card shows what is configured and what is still missing.</p>
    <p><a class="button" href="<?= $e($stepUrl('credentials')) ?>">Start setup</a></p>
    <?php include __DIR__ . '/setup-status.php'; ?>

<?php elseif ($step === 'credentials'): ?>
    <h2>Credentials</h2>
    <?php if ($store_problem !== null): ?>
        <div class="panel setup-card">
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
        <section class="setup-card" id="credential-<?= $e($name) ?>">
            <h3><?= $e($c['label']) ?></h3>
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
                        <input type="password" name="credential" required maxlength="8000" autocomplete="new-password" spellcheck="false">
                    </label>
                    <button type="submit"><?= $c['saved_at'] !== null ? 'Replace' : 'Save' ?></button>
                </form>
            <?php endif; ?>
            <?php if ($c['saved_at'] !== null): ?>
                <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="stack">
                    <?= $hidden('remove_credential') ?>
                    <input type="hidden" name="name" value="<?= $e($name) ?>">
                    <label class="check"><input type="checkbox" name="confirm" value="1" required> <span>Remove the saved <?= $e($c['label']) ?></span></label>
                    <button type="submit" class="text-btn">Remove</button>
                </form>
            <?php endif; ?>
            <p class="muted-admin setup-hint">Server setting: <code><?= $e($c['env']) ?></code> or <code>providers.<?= $e($c['adapter']) ?>.<?= $e($c['field']) ?></code></p>
        </section>
    <?php endforeach; ?>
    </div>

<?php elseif ($step === 'models'): ?>
    <h2>Models and connection settings</h2>
    <p>Enter the model IDs your provider account supports. The suggestions are examples; any model ID from the provider's documentation can be used.</p>
    <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="stack setup-form">
        <?= $hidden('save_models') ?>
        <fieldset class="setup-card">
            <legend>Models</legend>
            <?php foreach (Providers::SUGGESTED_MODELS as $role => $suggestions): ?>
                <label><?= $e(Providers::ROLES[$role]['label']) ?> model ID
                    <input name="<?= $e($role) ?>" list="models-<?= $e($role) ?>" maxlength="80" value="<?= $e($was('save_models', $role, $overview[$role]['model'])) ?>" autocomplete="off">
                </label>
                <datalist id="models-<?= $e($role) ?>"><?php foreach ($suggestions as $s): ?><option value="<?= $e($s) ?>"></option><?php endforeach; ?></datalist>
            <?php endforeach; ?>
        </fieldset>
        <fieldset class="setup-card">
            <legend>Audio assembly</legend>
            <label>CloudConvert region
                <select name="region">
                    <?php foreach (['eu-central' => 'EU Central', 'us-east' => 'US East', 'global' => 'Global'] as $v => $l): ?>
                        <option value="<?= $e($v) ?>" <?= $assembler['region'] === $v ? 'selected' : '' ?>><?= $e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </fieldset>
        <fieldset class="setup-card">
            <legend>SMTP notifications</legend>
            <label>SMTP host <input name="smtp_host" value="<?= $e($was('save_models', 'smtp_host', $smtp['host'])) ?>" maxlength="255"></label>
            <label>Port
                <select name="smtp_port">
                    <?php foreach (['587' => '587 (STARTTLS)', '465' => '465 (TLS)'] as $v => $l): ?>
                        <option value="<?= $v ?>" <?= (string) $smtp['port'] === (string) $v ? 'selected' : '' ?>><?= $e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Username <input name="smtp_username" value="<?= $e($was('save_models', 'smtp_username', $smtp['username'])) ?>" maxlength="255" autocomplete="off"></label>
            <label>Sender address <input type="email" name="smtp_from" value="<?= $e($was('save_models', 'smtp_from', $smtp['from'])) ?>" maxlength="255"></label>
            <label>Recipient address <input type="email" name="smtp_to" value="<?= $e($was('save_models', 'smtp_to', $smtp['to'])) ?>" maxlength="255"></label>
        </fieldset>
        <button type="submit">Save provider settings</button>
    </form>

<?php elseif ($step === 'voices'): ?>
    <h2>Presenter voices</h2>
    <p>Enter the ElevenLabs voice ID for each presenter. You can hear a short sample of both voices from a finished live draft.</p>
    <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="stack setup-wide">
        <?= $hidden('save_voices') ?>
        <div class="setup-grid">
        <?php foreach ($voices as $slot => $v): ?>
            <fieldset class="setup-card">
                <legend>Presenter <?= $e($slot) ?></legend>
                <label>Display name <input name="voice_name_<?= $e($slot) ?>" maxlength="80" value="<?= $e($was('save_voices', 'voice_name_' . $slot, (string) ($v['name'] ?? ''))) ?>"></label>
                <label>Voice ID <input name="voice_id_<?= $e($slot) ?>" maxlength="80" value="<?= $e($was('save_voices', 'voice_id_' . $slot, (string) ($v['external_voice_id'] ?? ''))) ?>" autocomplete="off"></label>
                <label>Accent <input name="accent_<?= $e($slot) ?>" maxlength="40" value="<?= $e((string) ($v['accent'] ?? 'British')) ?>"></label>
                <label class="check"><input type="checkbox" name="authorised_<?= $e($slot) ?>" value="1" <?= !empty($v['authorised']) ? 'checked' : '' ?>> <span>I am authorised to use this voice</span></label>
                <?php if ($v !== null): ?><p class="muted-admin">Check status: <?= $e($v['validation_status']) ?></p><?php endif; ?>
            </fieldset>
        <?php endforeach; ?>
        </div>
        <button type="submit">Save voices</button>
    </form>

<?php elseif ($step === 'budget'): ?>
    <h2>Budget</h2>
    <p>Both limits are required. Without them no paid call is allowed. Limits count money already spent and money reserved for calls in progress.</p>
    <form method="post" action="<?= $e($url('/admin/setup')) ?>" class="stack setup-card">
        <?= $hidden('save_budget') ?>
        <label>Monthly limit (£) <input name="monthly" inputmode="decimal" value="<?= $e($was('save_budget', 'monthly', $budgets['monthly']['limit'] === null ? '' : Money::exactGbp($budgets['monthly']['limit']))) ?>"></label>
        <label>Per-run limit (£) <input name="run" inputmode="decimal" value="<?= $e($was('save_budget', 'run', $budgets['run']['limit'] === null ? '' : Money::exactGbp($budgets['run']['limit']))) ?>"></label>
        <label>Warning threshold (%) <input name="warning" type="number" min="1" max="100" required value="<?= (int) $budgets['monthly']['warning_pct'] ?>"></label>
        <button type="submit">Save limits</button>
    </form>
    <h2>Estimated pricing</h2>
    <p>Copy prices from each provider's current price list, converted to pounds. Each estimate adds <?= SetupService::HEADROOM_PCT ?>% headroom. A provider without a price for its chosen model cannot make paid calls. For research, script and voices, enter the amount for a whole episode. Live drafts reserve for each request based on its actual size.</p>
    <div class="setup-grid">
    <?php foreach (Providers::ROLES as $role => $def): if (!$def['paid']) { continue; } $o = $overview[$role]; $p = $o['price']; ?>
        <section class="setup-card" id="price-<?= $e($role) ?>">
            <h3><?= $e($def['label']) ?></h3>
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
                    <label>Price (£) <input name="amount" inputmode="decimal" required value="<?= $e($was('save_price', 'amount', $p ? Money::exactGbp((int) $p['per_unit_micros']) : '', $role)) ?>"></label>
                    <label>per number of <?= $e($def['unit']) ?> <input name="quantity" type="number" min="1" max="10000000" required value="<?= (int) ($p['quantity'] ?? $def['quantity']) ?>"></label>
                    <label>Estimated <?= $e($def['unit']) ?> per call <input name="units" type="number" min="1" max="10000000" required value="<?= $p ? (int) $p['estimated_units'] : ($def['quantity'] === 1 || $def['meter'] === 'searches' ? '1' : '') ?>"></label>
                    <label>Source note <input name="note" maxlength="255" value="<?= $e((string) ($p['source_note'] ?? '')) ?>"></label>
                    <button type="submit">Save price</button>
                </form>
                <?php if ($p): ?>
                    <form method="post" action="<?= $e($url('/admin/setup')) ?>">
                        <?= $hidden('clear_price') ?>
                        <input type="hidden" name="role" value="<?= $e($role) ?>">
                        <button type="submit" class="text-btn">Clear price</button>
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
    <section class="setup-card">
        <p>Monthly limit: <?= $budgets['monthly']['limit'] === null ? 'not set' : $e($gbp($budgets['monthly']['limit'])) ?> · used this month <?= $e(Money::gbpFromMicros($spend['committed'] + $spend['reserved'])) ?></p>
        <p>Per-run limit: <?= $budgets['run']['limit'] === null ? 'not set' : $e($gbp($budgets['run']['limit'])) ?></p>
        <p>One estimated call of each priced provider: <?= $e($gbp($total)) ?></p>
    </section>
    <div class="setup-grid">
    <?php foreach ($overview as $role => $o): $g = $gates[$role] ?? null; ?>
        <section class="setup-card" id="review-<?= $e($role) ?>">
            <h3><?= $e($o['label']) ?></h3>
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
                    <button type="submit" class="text-btn">Test connection</button>
                </form>
            <?php else: ?>
                <p class="muted-admin"><?= $e(ProviderProbe::UNTESTED[$role] ?? '') ?></p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($next !== null && $step !== 'overview'): ?>
    <p><a class="button" href="<?= $e($stepUrl($next)) ?>">Next: <?= $e(SetupController::STEPS[$next]) ?></a></p>
<?php endif; ?>
