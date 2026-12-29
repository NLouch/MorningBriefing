<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Setup;

/** Turns an ElevenLabs error body into known codes and fixed wording. */
final class ElevenLabsError
{
    public const PERMISSIONS = ['models_read', 'voices_read', 'text_to_speech', 'user_read'];

    private const GENERIC = ['unauthorized', 'forbidden', 'bad_request', 'payment_required'];

    private const PERMISSION_CODES = ['missing_permissions', 'insufficient_permissions'];

    public const VOICE_CODES = ['voice_not_found', 'invalid_voice_id', 'voice_access_denied'];

    private const MESSAGES = [
        'invalid_api_key' => 'ElevenLabs says this API key is invalid. Copy the key again from ElevenLabs and replace it here.',
        'needs_authorization' => 'ElevenLabs says this API key is invalid. Copy the key again from ElevenLabs and replace it here.',
        'missing_api_key' => 'ElevenLabs did not receive an API key. Replace the saved key and try again.',
        'unauthorized' => 'ElevenLabs did not accept this API key.',
        'forbidden' => 'ElevenLabs refused access. Check whether the key has an IP allowlist that leaves out this server.',
        'detected_unusual_activity' => 'ElevenLabs has paused free tier access on this account for unusual activity. Shared hosting IP addresses often trigger this. A paid ElevenLabs plan removes the block.',
        'quota_exceeded' => 'This ElevenLabs account or API key has run out of credits.',
        'insufficient_credits' => 'This ElevenLabs account or API key has run out of credits.',
        'too_many_concurrent_requests' => 'ElevenLabs says too many requests are running at once. Try again shortly.',
        'concurrent_limit_exceeded' => 'ElevenLabs says too many requests are running at once. Try again shortly.',
        'rate_limit_exceeded' => 'ElevenLabs is rate limiting this account. Try again later.',
        'system_busy' => 'ElevenLabs is busy right now. Try again later.',
        'service_unavailable' => 'ElevenLabs is temporarily unavailable. Try again later.',
        'maintenance' => 'ElevenLabs is under maintenance. Try again later.',
        'workspace_access_denied' => 'This ElevenLabs API key does not have access to its workspace.',
        'subscription_required' => 'ElevenLabs requires a paid subscription for this.',
        'feature_not_available' => 'This feature is not available on the current ElevenLabs plan.',
        'paid_plan_required' => 'This voice or feature needs a paid ElevenLabs plan. Choose a voice from your own account or upgrade the plan.',
        'free_users_not_allowed' => 'ElevenLabs does not allow this on the free plan.',
        'model_not_found' => 'ElevenLabs does not recognise the chosen model.',
        'unsupported_model' => 'ElevenLabs does not support the chosen model for this request.',
        'model_access_denied' => 'This ElevenLabs account cannot use the chosen model.',
        'text_too_long' => 'A script line is too long for this ElevenLabs model.',
        'payment_required' => 'ElevenLabs needs payment or more credits on this account.',
    ];

    public function __construct(public readonly string $code, public readonly ?string $permission)
    {
    }

    public static function parse(string $body): self
    {
        $json = json_decode($body, true);
        $detail = is_array($json) && is_array($json['detail'] ?? null) ? $json['detail'] : [];
        $codes = [];
        foreach (['code', 'status'] as $field) {
            $value = $detail[$field] ?? null;
            if (is_string($value) && preg_match('/^[a-z][a-z0-9_]{0,47}\z/', $value) === 1) {
                $codes[] = $value;
            }
        }
        $specific = array_values(array_diff($codes, self::GENERIC));
        $known = array_values(array_filter($specific, self::known(...)));
        $code = $known[0] ?? $specific[0] ?? $codes[0] ?? '';
        if ($code === '' && ($detail['type'] ?? null) === 'payment_required') {
            $code = 'payment_required';
        }

        $permission = null;
        if (in_array($code, self::PERMISSION_CODES, true)) {
            $text = (is_string($detail['message'] ?? null) ? $detail['message'] : '') . ' ' . (is_string($detail['param'] ?? null) ? $detail['param'] : '');
            foreach (self::PERMISSIONS as $name) {
                if (preg_match('/(?<![a-z0-9_])' . $name . '(?![a-z0-9_])/', $text) === 1) {
                    $permission = $name;
                    break;
                }
            }
        }
        return new self($code, $permission);
    }

    private static function known(string $code): bool
    {
        return isset(self::MESSAGES[$code]) || in_array($code, self::PERMISSION_CODES, true) || in_array($code, self::VOICE_CODES, true);
    }

    public function isPermission(): bool
    {
        return in_array($this->code, self::PERMISSION_CODES, true);
    }

    public function isVoice(): bool
    {
        return in_array($this->code, self::VOICE_CODES, true);
    }

    /** @return string|null Fixed wording, or null when there is no usable code. */
    public function message(int $status, #[\SensitiveParameter] string $key): ?string
    {
        if ($this->isPermission()) {
            $what = $this->permission !== null ? 'the ' . $this->permission . ' permission' : 'a permission this check needs';
            return 'ElevenLabs accepted the key, but it is missing ' . $what . '. Add it to the key in ElevenLabs.';
        }
        if (isset(self::MESSAGES[$this->code])) {
            return self::MESSAGES[$this->code];
        }
        if ($this->code === '' || $this->code === 'bad_request' || str_contains(strtolower($key), $this->code)) {
            return null;
        }
        return 'ElevenLabs returned the error ' . $this->code . ' (HTTP ' . $status . ').';
    }
}
