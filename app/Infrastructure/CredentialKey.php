<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure;

/**
 * Finds the credential encryption key: a configured one, or a private file the CLI creates once.
 * Error messages never contain the key.
 */
final class CredentialKey
{
    public const RELATIVE_PATH = 'config/credentials.key';

    public static function path(array $config): string
    {
        $custom = (string) ($config['credentials']['key_file'] ?? '');
        return $custom !== '' ? $custom : rtrim((string) $config['root'], '/') . '/' . self::RELATIVE_PATH;
    }

    public static function configured(array $config): string
    {
        return trim((string) ($config['credentials']['encryption_key'] ?? ''));
    }

    /** Recognises template text from the instructions, examples and docs. */
    public static function isPlaceholder(#[\SensitiveParameter] string $value): bool
    {
        $value = trim($value, " \t\n\r\"'`");
        if (preg_match('/^(<[^<>]+>|\[[^\[\]]*\]|\{[^{}]*\})$/', $value) === 1) {
            return true;
        }
        $words = trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($value)));
        return preg_match('/^(generate (a|your|new)|paste|your\s|insert|replace (this|me|with)|enter (a|your)|change ?me|fill in)\b/', $words) === 1
            || preg_match('/\b(random (value|string|key|secret|characters|bytes)|new random|placeholder|change ?me|replace (me|this)|key goes here|bin2hex random|openssl rand)\b/', $words) === 1;
    }

    /** A fixed description of why a configured key is not used, or null when it is usable. */
    public static function unusableReason(#[\SensitiveParameter] string $value, array $others): ?string
    {
        $value = trim($value);
        return match (true) {
            self::isPlaceholder($value) => 'it is a placeholder',
            strlen($value) < CredentialStore::MIN_KEY_LENGTH => 'it is too short',
            in_array($value, array_map(static fn ($o): string => trim((string) $o), $others), true) => 'it matches the app key or the backup key',
            default => null,
        };
    }

    /** @return list<string> */
    private static function others(array $config): array
    {
        return [(string) ($config['key'] ?? ''), (string) ($config['backup']['encryption_key'] ?? '')];
    }

    /** Runs ensure() with the configuration the web app loads and returns safe lines to print. */
    public static function ensureFromFiles(Database $db, string $root): array
    {
        \MorningBrief\Env::loadAppFiles($root);
        $config = require $root . '/config/app.php';
        $local = $root . '/config/local.php';
        if (is_file($local) && (string) ($config['env'] ?? '') !== 'test') {
            $config = array_replace_recursive($config, require $local);
        }
        return self::report($db, $config);
    }

    /**
     * @return list<array{level: 'info'|'warning', message: string}>
     */
    public static function report(Database $db, array $config, ?Cipher $cipher = null): array
    {
        $cipher ??= new Cipher();
        $outcome = self::ensure($db, $config, $cipher);
        $lines = [];
        $configured = self::configured($config);
        $reason = $configured !== '' && $cipher->available() ? self::unusableReason($configured, self::others($config)) : null;
        if ($reason !== null && in_array($outcome, ['created', 'existing'], true)) {
            $lines[] = ['level' => 'info', 'message' => 'Ignoring the configured credential encryption key because ' . $reason . '. config/local.php was not changed.'];
        }
        $lines[] = match ($outcome) {
            'no_cipher' => ['level' => 'warning', 'message' => 'Credential storage is off: neither the OpenSSL nor the sodium PHP extension is available. No credential key file was created.'],
            'unusable' => ['level' => 'warning', 'message' => 'Credential storage is off: the configured credential encryption key cannot be used because ' . $reason . ', and saved credentials exist. No key file was created.'],
            'placeholder_in_use' => ['level' => 'warning', 'message' => 'Still using the configured credential encryption key, although it is a placeholder, because saved credentials were encrypted with it. Remove those credentials and run php bin/migrate.php to switch to a generated key.'],
            default => ['level' => 'info', 'message' => self::describe($outcome)],
        };
        return $lines;
    }

    /**
     * Chooses which key to use. Shared by the CLI and the web app.
     *
     * @return 'config'|'placeholder_in_use'|'file'|'blocked'
     */
    private static function choice(Database $db, array $config, Cipher $cipher): string
    {
        $configured = self::configured($config);
        $others = self::others($config);
        if ($configured === '') {
            return 'file';
        }
        if (self::unusableReason($configured, $others) === null) {
            return 'config';
        }
        $saved = self::hasCredentials($db);
        if ($saved) {
            $placeholder = new CredentialStore($db, $configured, $others, null, 'config', $cipher);
            if ($placeholder->available()) {
                foreach (array_keys($placeholder->saved()) as $name) {
                    if ($placeholder->reveal((string) $name) !== null) {
                        return 'placeholder_in_use';
                    }
                }
            }
        }
        return $saved && !self::exists(self::path($config)) ? 'blocked' : 'file';
    }

    /** Read-only lookup for the web app. */
    public static function store(Database $db, array $config, ?Cipher $cipher = null): CredentialStore
    {
        $others = self::others($config);
        $configured = self::configured($config);
        $cipher ??= new Cipher();
        if (!$cipher->available()) {
            return new CredentialStore($db, $configured, $others, null, 'config', $cipher);
        }
        $choice = self::choice($db, $config, $cipher);
        if ($choice === 'config' || $choice === 'placeholder_in_use') {
            return new CredentialStore($db, $configured, $others, null, 'config', $cipher);
        }
        if ($choice === 'blocked') {
            return new CredentialStore($db, '', $others, 'Saved credentials exist, but the configured credential encryption key cannot be used because ' . self::unusableReason($configured, $others) . ' and ' . self::RELATIVE_PATH . ' is missing.', 'file', $cipher);
        }
        $path = self::path($config);
        if (!self::exists($path)) {
            if (self::hasCredentials($db)) {
                $problem = self::missingMessage();
            } elseif ($configured !== '') {
                $problem = 'The configured credential encryption key cannot be used because ' . self::unusableReason($configured, $others) . ', and the key file ' . self::RELATIVE_PATH . ' has not been created yet.';
            } else {
                $problem = 'The credential key file ' . self::RELATIVE_PATH . ' has not been created yet.';
            }
            return new CredentialStore($db, '', $others, $problem, 'file', $cipher);
        }
        $value = self::read($path);
        if ($value === null) {
            return new CredentialStore($db, '', $others, self::invalidMessage(), 'file', $cipher);
        }
        return new CredentialStore($db, $value, $others, null, 'file', $cipher);
    }

    /**
     * Creates the key file when no usable key is configured or stored and no credentials exist.
     *
     * @return 'configured'|'placeholder_in_use'|'unusable'|'no_cipher'|'existing'|'created'
     * @throws CredentialKeyException when the key is missing for saved credentials or cannot be used.
     */
    public static function ensure(Database $db, array $config, ?Cipher $cipher = null): string
    {
        $cipher ??= new Cipher();
        if (!$cipher->available()) {
            return 'no_cipher';
        }
        $choice = self::choice($db, $config, $cipher);
        if ($choice === 'config') {
            return 'configured';
        }
        if ($choice === 'placeholder_in_use') {
            return 'placeholder_in_use';
        }
        if ($choice === 'blocked') {
            return 'unusable';
        }
        $path = self::path($config);
        if (self::exists($path)) {
            return self::verify($db, $config, 'existing', $cipher);
        }
        if (self::hasCredentials($db)) {
            throw new CredentialKeyException(self::missingMessage());
        }
        $created = self::create($path);
        return self::verify($db, $config, $created ? 'created' : 'existing', $cipher);
    }

    public static function describe(string $outcome): string
    {
        return match ($outcome) {
            'configured' => 'Using the configured credential encryption key.',
            'created' => 'Created the credential encryption key in ' . self::RELATIVE_PATH . '.',
            default => 'Credential encryption key already present in ' . self::RELATIVE_PATH . '.',
        };
    }

    /** @return 'existing'|'created' */
    private static function verify(Database $db, array $config, string $outcome, Cipher $cipher): string
    {
        $store = self::store($db, $config, $cipher);
        if (!$store->available()) {
            throw new CredentialKeyException((string) $store->problem());
        }
        return $outcome;
    }

    private static function exists(string $path): bool
    {
        clearstatcache(true, $path);
        return file_exists($path) || is_link($path);
    }

    private static function read(string $path): ?string
    {
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            return null;
        }
        $value = trim((string) @file_get_contents($path, false, null, 0, 4096));
        return preg_match('/^[0-9a-f]{64}$/', $value) === 1 ? $value : null;
    }

    /** Publishes a complete key file without ever replacing an existing one. */
    private static function create(string $path): bool
    {
        $dir = dirname($path);
        $temp = $dir . '/.credentials.key.' . bin2hex(random_bytes(8)) . '.tmp';
        $contents = bin2hex(random_bytes(32)) . "\n";
        $mask = umask(0077);
        try {
            $handle = @fopen($temp, 'xb');
            if ($handle === false) {
                throw new CredentialKeyException('Could not create the credential key file ' . self::RELATIVE_PATH . '.');
            }
            @chmod($temp, 0600);
            $written = fwrite($handle, $contents);
            fflush($handle);
            fclose($handle);
            if ($written !== strlen($contents)) {
                throw new CredentialKeyException('Could not write the credential key file ' . self::RELATIVE_PATH . '.');
            }
            if (function_exists('link') && @link($temp, $path)) {
                return true;
            }
            if (self::exists($path)) {
                return false;
            }
            // Filesystems without hard links: exclusive create still refuses to replace a file.
            $direct = @fopen($path, 'xb');
            if ($direct === false) {
                if (self::exists($path)) {
                    return false;
                }
                throw new CredentialKeyException('Could not create the credential key file ' . self::RELATIVE_PATH . '.');
            }
            @chmod($path, 0600);
            $written = fwrite($direct, $contents);
            fflush($direct);
            fclose($direct);
            if ($written !== strlen($contents)) {
                throw new CredentialKeyException('Could not write the credential key file ' . self::RELATIVE_PATH . '.');
            }
            return true;
        } finally {
            umask($mask);
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    private static function hasCredentials(Database $db): bool
    {
        return (int) $db->pdo()->query('SELECT COUNT(*) FROM credentials')->fetchColumn() > 0;
    }

    private static function missingMessage(): string
    {
        return 'Saved credentials exist but their key file ' . self::RELATIVE_PATH . ' is missing. Restore that file; no new key was created.';
    }

    private static function invalidMessage(): string
    {
        return 'The credential key file ' . self::RELATIVE_PATH . ' is unreadable or invalid. Restore a valid copy; it was left unchanged.';
    }
}
