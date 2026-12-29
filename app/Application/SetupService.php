<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Budget\Money;
use MorningBrief\Domain\Setup\Providers;
use MorningBrief\Infrastructure\CredentialStore;
use MorningBrief\Infrastructure\Database;

/** Stores and reports provider, voice, pricing and budget setup. Never calls a provider. */
final class SetupService
{
    public const PRESENTERS = ['A', 'B'];
    public const HEADROOM_PCT = 20;

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly CredentialStore $store,
        private readonly array $config,
    ) {
    }

    public function store(): CredentialStore
    {
        return $this->store;
    }

    private function configValue(string $adapter, string $field): string
    {
        return trim((string) ($this->config['providers'][$adapter][$field] ?? ''));
    }

    /** Server-side use only. A key set in server configuration takes precedence. */
    public function credential(string $name): ?string
    {
        $def = Providers::CREDENTIALS[$name] ?? null;
        if ($def === null) {
            return null;
        }
        $configured = $this->configValue($def['adapter'], $def['field']);
        $value = $configured !== '' ? $configured : $this->store->reveal($name);
        if ($value === null || $name === 'smtp') {
            return $value;
        }
        $clean = self::cleanKey($value);
        return $clean === '' ? $value : $clean;
    }

    /** @return array{source:string,saved_at:?string} */
    public function credentialStatus(string $name): array
    {
        $def = Providers::CREDENTIALS[$name];
        $saved = $this->store->saved()[$name] ?? null;
        if ($this->configValue($def['adapter'], $def['field']) !== '') {
            return ['source' => 'config', 'saved_at' => $saved];
        }
        if ($saved === null) {
            return ['source' => 'none', 'saved_at' => null];
        }
        return ['source' => $this->store->reveal($name) === null ? 'unreadable' : 'stored', 'saved_at' => $saved];
    }

    public function saveCredential(string $name, #[\SensitiveParameter] string $value): void
    {
        $def = Providers::CREDENTIALS[$name] ?? null;
        if ($def === null) {
            throw new \InvalidArgumentException('Unknown credential.');
        }
        if ($this->configValue($def['adapter'], $def['field']) !== '') {
            throw new \InvalidArgumentException('That credential comes from the server configuration. Change it there.');
        }
        if ($name !== 'smtp') {
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new \InvalidArgumentException('Enter a credential without unusual characters.');
            }
            $value = self::cleanKey($value);
            if ($value !== '' && preg_match('/^[\x21-\x7e]+$/D', $value) !== 1) {
                throw new \InvalidArgumentException('API keys cannot contain spaces or unusual characters. Copy the key again.');
            }
        }
        if ($value === '' || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new \InvalidArgumentException('Enter a credential without control characters.');
        }
        if (!$this->store->available()) {
            throw new \InvalidArgumentException((string) $this->store->problem());
        }
        $this->store->put($name, $value);
        $this->clearValidation($def['adapter']);
    }

    /** Removes surrounding whitespace, invisible characters and stray quotes from an API key. */
    public static function cleanKey(#[\SensitiveParameter] string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return trim($value);
        }
        $edge = '[\s\p{Z}\p{Cf}\p{Cc}"\'`\x{2018}-\x{201F}\x{AB}\x{BB}]';
        return (string) preg_replace('/^' . $edge . '+|' . $edge . '+$/u', '', $value);
    }

    public function removeCredential(string $name): bool
    {
        $def = Providers::CREDENTIALS[$name] ?? null;
        if ($def === null) {
            throw new \InvalidArgumentException('Unknown credential.');
        }
        $removed = $this->store->remove($name);
        $this->clearValidation($def['adapter']);
        return $removed;
    }

    private function clearValidation(string $adapter): void
    {
        $this->db->pdo()->prepare('UPDATE provider_profiles SET validated_at = NULL, capability_json = NULL WHERE adapter_key = ?')->execute([$adapter]);
    }

    /** @return array<string, array<string, mixed>> */
    private function profiles(): array
    {
        $out = [];
        foreach ($this->db->pdo()->query('SELECT * FROM provider_profiles')->fetchAll() as $row) {
            $row['options'] = json_decode((string) ($row['options_json'] ?? '{}'), true) ?: [];
            $row['check'] = json_decode((string) ($row['capability_json'] ?? '{}'), true) ?: [];
            $out[(string) $row['kind']] = $row;
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function weather(): array
    {
        return (array) $this->settings->get('weather');
    }

    public function profileId(string $role): ?int
    {
        $kind = Providers::ROLES[$role]['kind'] ?? '';
        $id = $this->profiles()[$kind]['id'] ?? null;
        return $id === null ? null : (int) $id;
    }

    public function model(string $role): string
    {
        $def = Providers::ROLES[$role];
        if ($def['model_key'] === null) {
            return '';
        }
        $profile = $this->profiles()[$def['kind']] ?? [];
        $saved = $def['model_key'] === 'model' ? (string) ($profile['model'] ?? '') : (string) ($profile['options'][$def['model_key']] ?? '');
        return $saved !== '' ? $saved : $this->configValue($def['adapter'], (string) $def['config_model']);
    }

    /** @return array<string, string> */
    public function options(string $kind): array
    {
        $adapter = $kind === 'notify' ? 'smtp' : 'cloudconvert';
        $fields = $kind === 'notify' ? ['host', 'port', 'username', 'from', 'to'] : ['region'];
        $saved = $this->profiles()[$kind]['options'] ?? [];
        $out = [];
        foreach ($fields as $field) {
            $value = (string) ($saved[$field] ?? '');
            $out[$field] = $value !== '' ? $value : $this->configValue($adapter, $field);
        }
        return $out;
    }

    /** @param array<string, mixed> $input */
    public function saveModels(array $input): void
    {
        $models = [];
        foreach (Providers::ROLES as $role => $def) {
            if ($def['model_key'] === null) {
                continue;
            }
            $id = trim((string) ($input[$role] ?? ''));
            if ($id !== '' && !Providers::validId($id)) {
                throw new \InvalidArgumentException($def['label'] . ' model ID can use letters, numbers and . _ : / - only.');
            }
            $models[$role] = $id;
        }
        $region = trim((string) ($input['region'] ?? ''));
        if ($region !== '' && !in_array($region, ['eu-central', 'us-east', 'global'], true)) {
            throw new \InvalidArgumentException('Choose a CloudConvert region.');
        }
        $smtp = [];
        foreach (['host', 'port', 'username', 'from', 'to'] as $field) {
            $smtp[$field] = mb_substr(trim((string) ($input['smtp_' . $field] ?? '')), 0, 255);
            if (preg_match('/[\x00-\x1f\x7f]/', $smtp[$field]) === 1) {
                throw new \InvalidArgumentException('SMTP settings cannot contain control characters.');
            }
        }
        if ($smtp['host'] !== '' && preg_match('/^[a-z0-9.-]+$/i', $smtp['host']) !== 1) {
            throw new \InvalidArgumentException('Enter the SMTP host as a hostname such as smtp.example.com.');
        }
        if ($smtp['port'] !== '' && !in_array($smtp['port'], ['465', '587'], true)) {
            throw new \InvalidArgumentException('Use SMTP port 465 or 587.');
        }
        foreach (['from' => 'sender', 'to' => 'recipient'] as $field => $label) {
            if ($smtp[$field] !== '' && filter_var($smtp[$field], FILTER_VALIDATE_EMAIL) === false) {
                throw new \InvalidArgumentException('Enter a valid SMTP ' . $label . ' email address.');
            }
        }
        $this->writeProfile('llm', $models['research'], ['script_model' => $models['script']]);
        $this->writeProfile('image', $models['image'], []);
        $this->writeProfile('tts', $models['tts'], []);
        $this->writeProfile('assembler', '', ['region' => $region]);
        $this->writeProfile('notify', '', $smtp);
        $this->db->pdo()->prepare("UPDATE voices SET model = ?, validation_status = 'unverified', updated_at = ? WHERE provider = 'elevenlabs' AND COALESCE(model, '') <> ?")
            ->execute([$this->model('tts'), $this->db->now(), $this->model('tts')]);
    }

    /** @param array<string, string> $options */
    private function writeProfile(string $kind, string $model, array $options): void
    {
        $current = $this->profiles()[$kind] ?? null;
        if ($current === null) {
            return;
        }
        $merged = $options + $current['options'];
        ksort($merged);
        $before = $current['options'];
        ksort($before);
        if ((string) $current['model'] === $model && array_filter($before) == array_filter($merged)) {
            return;
        }
        $this->db->pdo()->prepare('UPDATE provider_profiles SET model = ?, options_json = ?, validated_at = NULL, capability_json = NULL, updated_at = ? WHERE kind = ?')
            ->execute([$model, json_encode($merged, JSON_UNESCAPED_SLASHES), $this->db->now(), $kind]);
    }

    /** @return array<string, array<string, mixed>|null> */
    public function voices(): array
    {
        $slots = $this->settings->get('presenters');
        $slots = is_array($slots) ? $slots : [];
        $stmt = $this->db->pdo()->prepare('SELECT * FROM voices WHERE id = ?');
        $out = [];
        foreach (self::PRESENTERS as $slot) {
            $stmt->execute([(int) ($slots[$slot] ?? 0)]);
            $out[$slot] = $stmt->fetch() ?: null;
        }
        return $out;
    }

    /** @param array<string, mixed> $input */
    public function saveVoices(array $input, int $userId): void
    {
        $parsed = [];
        foreach (self::PRESENTERS as $slot) {
            $id = trim((string) ($input['voice_id_' . $slot] ?? ''));
            $name = mb_substr(trim((string) ($input['voice_name_' . $slot] ?? '')), 0, 80);
            if ($id === '') {
                $parsed[$slot] = null;
                continue;
            }
            if (!Providers::validId($id)) {
                throw new \InvalidArgumentException('Presenter ' . $slot . ' voice ID is not valid.');
            }
            if (empty($input['authorised_' . $slot])) {
                throw new \InvalidArgumentException('Confirm that you are authorised to use the Presenter ' . $slot . ' voice.');
            }
            $parsed[$slot] = [
                'id' => $id,
                'name' => $name !== '' ? $name : 'Presenter ' . $slot,
                'accent' => mb_substr(trim((string) ($input['accent_' . $slot] ?? '')), 0, 40) ?: 'British',
            ];
        }
        if ($parsed['A'] !== null && $parsed['B'] !== null && strcasecmp($parsed['A']['id'], $parsed['B']['id']) === 0) {
            throw new \InvalidArgumentException('Choose two different presenter voices.');
        }
        $pdo = $this->db->pdo();
        $now = $this->db->now();
        $model = $this->model('tts');
        $slots = [];
        $upsert = $pdo->prepare(
            "INSERT INTO voices (provider, external_voice_id, name, locale, accent, model, settings_json, authorised, enabled, validation_status, created_at, updated_at)
             VALUES ('elevenlabs', ?, ?, 'en-GB', ?, ?, ?, 1, 1, 'unverified', ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), name = VALUES(name), accent = VALUES(accent), model = VALUES(model), settings_json = VALUES(settings_json), authorised = 1, enabled = 1, validation_status = 'unverified', updated_at = VALUES(updated_at)"
        );
        foreach ($parsed as $slot => $voice) {
            if ($voice === null) {
                $slots[$slot] = null;
                continue;
            }
            $upsert->execute([$voice['id'], $voice['name'], $voice['accent'], $model, json_encode(['permission_confirmed_at' => $now]), $now, $now]);
            $slots[$slot] = (int) $pdo->lastInsertId();
        }
        $keep = array_values(array_filter($slots)) ?: [0];
        $pdo->exec("UPDATE voices SET enabled = 0 WHERE provider = 'elevenlabs' AND id NOT IN (" . implode(',', $keep) . ')');
        $this->settings->put('presenters', $slots, $userId);
    }

    public function markVoice(int $id, bool $ok): void
    {
        $this->db->pdo()->prepare('UPDATE voices SET validation_status = ?, updated_at = ? WHERE id = ?')
            ->execute([$ok ? 'verified' : 'failed', $this->db->now(), $id]);
    }

    /** @return array<string, mixed>|null Active price for the role's current model. */
    public function price(string $role): ?array
    {
        $def = Providers::ROLES[$role];
        if (!$def['paid']) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare('SELECT * FROM price_catalog WHERE provider = ? AND model = ? AND active = 1 ORDER BY id DESC LIMIT 1');
        $stmt->execute([$role, $this->model($role)]);
        $row = $stmt->fetch();
        if ($row === false || $row['currency'] !== 'GBP' || (int) $row['per_unit_micros'] <= 0 || (int) $row['quantity'] <= 0) {
            return null;
        }
        $row['estimate_micros'] = self::estimate((int) $row['per_unit_micros'], (int) $row['quantity'], (int) $row['estimated_units']);
        return $row;
    }

    /** Cost in micros for the given units, rounded up, with conservative headroom. */
    public static function estimate(int $perUnitMicros, int $quantity, int $units): int
    {
        $numerator = $perUnitMicros * $units * (100 + self::HEADROOM_PCT);
        $denominator = $quantity * 100;
        return max(1, intdiv($numerator, $denominator) + ($numerator % $denominator === 0 ? 0 : 1));
    }

    public function savePrice(string $role, string $amount, string $quantity, string $units, string $note): void
    {
        $def = Providers::ROLES[$role] ?? null;
        if ($def === null || !$def['paid']) {
            throw new \InvalidArgumentException('Unknown paid provider.');
        }
        $model = $this->model($role);
        if ($def['model_key'] !== null && $model === '') {
            throw new \InvalidArgumentException('Choose a model for ' . $def['label'] . ' before adding its price.');
        }
        $micros = Money::microsFromGbp($amount);
        if ($micros === null || $micros <= 0 || $micros > 1_000_000_000) {
            throw new \InvalidArgumentException('Enter a price in pounds between £0.000001 and £1,000.');
        }
        foreach ([$quantity, $units] as $n) {
            if (preg_match('/^\d{1,8}$/', trim($n)) !== 1 || (int) $n < 1 || (int) $n > 10_000_000) {
                throw new \InvalidArgumentException('Enter whole numbers of units between 1 and 10,000,000.');
            }
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE price_catalog SET active = 0 WHERE provider = ? AND model = ?')->execute([$role, $model]);
            $now = $this->db->now();
            $pdo->prepare('INSERT INTO price_catalog (provider, model, pricing_version, meter_type, per_unit_micros, quantity, estimated_units, currency, effective_at, source_note, active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)')
                ->execute([$role, $model, 'p' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3)), $def['meter'], $micros, (int) $quantity, (int) $units, 'GBP', $now, mb_substr(trim($note), 0, 255) ?: 'Entered in setup']);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function clearPrice(string $role): void
    {
        $this->db->pdo()->prepare('UPDATE price_catalog SET active = 0 WHERE provider = ?')->execute([$role]);
    }

    /** @return array<string, array{limit:?int,warning_pct:int}> */
    public function budgets(): array
    {
        $out = ['monthly' => ['limit' => null, 'warning_pct' => 80], 'run' => ['limit' => null, 'warning_pct' => 80]];
        foreach ($this->db->pdo()->query("SELECT * FROM budgets WHERE scope IN ('monthly', 'run') ORDER BY id")->fetchAll() as $row) {
            $limit = $row['limit_micros'] === null ? 0 : (int) $row['limit_micros'];
            $out[$row['scope']] = [
                'limit' => (int) $row['enabled'] === 1 && $row['currency'] === 'GBP' && $limit > 0 ? $limit : null,
                'warning_pct' => (int) $row['warning_pct'],
            ];
        }
        return $out;
    }

    public function saveBudgets(string $monthly, string $run, string $warning): void
    {
        $limits = [];
        foreach (['monthly' => $monthly, 'run' => $run] as $scope => $raw) {
            if (trim($raw) === '') {
                $limits[$scope] = null;
                continue;
            }
            $micros = Money::microsFromGbp($raw);
            if ($micros === null || $micros <= 0 || $micros > 100_000_000_000) {
                throw new \InvalidArgumentException('Enter the ' . $scope . ' limit in pounds, such as 20.00, or leave it empty.');
            }
            $limits[$scope] = $micros;
        }
        if ($limits['monthly'] !== null && $limits['run'] !== null && $limits['run'] > $limits['monthly']) {
            throw new \InvalidArgumentException('The per-run limit cannot be higher than the monthly limit.');
        }
        if (preg_match('/^\d{1,3}$/', trim($warning)) !== 1 || (int) $warning < 1 || (int) $warning > 100) {
            throw new \InvalidArgumentException('Enter a warning threshold between 1 and 100.');
        }
        $pdo = $this->db->pdo();
        foreach ($limits as $scope => $limit) {
            $stmt = $pdo->prepare('SELECT id FROM budgets WHERE scope = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$scope]);
            $id = $stmt->fetchColumn();
            if ($id === false) {
                $pdo->prepare("INSERT INTO budgets (scope, currency, limit_micros, warning_pct, hard_stop, effective_from, enabled) VALUES (?, 'GBP', ?, ?, 1, ?, 1)")
                    ->execute([$scope, $limit, (int) $warning, $this->db->now()]);
                continue;
            }
            $pdo->prepare("UPDATE budgets SET limit_micros = ?, warning_pct = ?, currency = 'GBP', hard_stop = 1, enabled = 1, effective_from = ? WHERE id = ?")
                ->execute([$limit, (int) $warning, $this->db->now(), $id]);
        }
    }

    /** @return array<string, string> Setup items still missing for a role, keyed by code. */
    public function missing(string $role): array
    {
        $def = Providers::ROLES[$role];
        $missing = [];
        foreach ($def['credentials'] as $name) {
            if ($this->credential($name) === null) {
                $missing['credential_' . $name] = Providers::CREDENTIALS[$name]['label'];
            }
        }
        if ($def['model_key'] !== null && $this->model($role) === '') {
            $missing['model'] = 'Model ID';
        }
        if ($role === 'tts') {
            foreach ($this->voices() as $slot => $voice) {
                if ($voice === null || (int) $voice['enabled'] !== 1 || (int) $voice['authorised'] !== 1) {
                    $missing['voice_' . $slot] = 'Presenter ' . $slot . ' voice';
                } elseif ($voice['validation_status'] === 'failed') {
                    $missing['voice_' . $slot] = 'A Presenter ' . $slot . ' voice that passes its check';
                }
            }
        }
        if ($role === 'smtp') {
            $options = $this->options('notify');
            foreach (['host' => 'SMTP host', 'username' => 'SMTP username', 'from' => 'Sender address', 'to' => 'Recipient address'] as $key => $label) {
                if ($options[$key] === '') {
                    $missing[$key] = $label;
                }
            }
        }
        if ($role === 'weather' && WeatherService::location((array) $this->settings->get('weather')) === null) {
            $missing['location'] = 'Weather location';
        }
        if ($def['paid'] && $this->price($role) === null) {
            $missing['price'] = 'Estimated price';
        }
        return $missing;
    }

    /** @return array<string, array<string, mixed>> Everything the setup pages show. Contains no secrets. */
    public function overview(): array
    {
        $profiles = $this->profiles();
        $out = [];
        foreach (Providers::ROLES as $role => $def) {
            $profile = $profiles[$def['kind']] ?? [];
            $credentials = [];
            foreach ($def['credentials'] as $name) {
                $credentials[$name] = Providers::CREDENTIALS[$name] + $this->credentialStatus($name);
            }
            $out[$role] = [
                'label' => $def['label'],
                'adapter' => $def['adapter'],
                'credentials' => $credentials,
                'has_model' => $def['model_key'] !== null,
                'model' => $this->model($role),
                'price' => $this->price($role),
                'missing' => $this->missing($role),
                'check' => $profile['check'][$role] ?? [],
                'checked_at' => $profile['check'][$role]['checked_at'] ?? null,
            ];
        }
        return $out;
    }

    /** @param array{ok:bool,message:string} $result */
    public function recordCheck(string $role, array $result): void
    {
        $kind = Providers::ROLES[$role]['kind'];
        $now = $this->db->now();
        $checks = $this->profiles()[$kind]['check'] ?? [];
        $checks[$role] = $result + ['checked_at' => $now];
        $this->db->pdo()->prepare('UPDATE provider_profiles SET validated_at = ?, capability_json = ? WHERE kind = ?')
            ->execute([$result['ok'] ? $now : null, json_encode($checks, JSON_UNESCAPED_SLASHES), $kind]);
    }
}
