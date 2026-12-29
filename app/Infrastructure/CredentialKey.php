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
    private const LEGACY_PLACEHOLDER = 'GENERATE_A_SEPARATE_CREDENTIAL_KEY';

    public static function path(array $config): string
    {
        $custom = (string) ($config['credentials']['key_file'] ?? '');
        return $custom !== '' ? $custom : rtrim((string) $config['root'], '/') . '/' . self::RELATIVE_PATH;
    }

    public static function configured(array $config): string
    {
        $value = (string) ($config['credentials']['encryption_key'] ?? '');
        // The old staging template's placeholder is not a key.
        return trim($value) === self::LEGACY_PLACEHOLDER ? '' : $value;
    }

    /** Runs ensure() with the configuration the web app loads. */
    public static function ensureFromFiles(Database $db, string $root): string
    {
        \MorningBrief\Env::loadAppFiles($root);
        $config = require $root . '/config/app.php';
        $local = $root . '/config/local.php';
        if (is_file($local) && (string) ($config['env'] ?? '') !== 'test') {
            $config = array_replace_recursive($config, require $local);
        }
        return self::ensure($db, $config);
    }

    /** Read-only lookup for the web app. */
    public static function store(Database $db, array $config): CredentialStore
    {
        $others = [(string) ($config['key'] ?? ''), (string) ($config['backup']['encryption_key'] ?? '')];
        $configured = self::configured($config);
        if (trim($configured) !== '') {
            return new CredentialStore($db, $configured, $others);
        }
        $path = self::path($config);
        if (!self::exists($path)) {
            $problem = self::hasCredentials($db) ? self::missingMessage() : 'The credential key file ' . self::RELATIVE_PATH . ' has not been created yet.';
            return new CredentialStore($db, '', $others, $problem, 'file');
        }
        $value = self::read($path);
        if ($value === null) {
            return new CredentialStore($db, '', $others, self::invalidMessage(), 'file');
        }
        return new CredentialStore($db, $value, $others, null, 'file');
    }

    /**
     * Creates the key file when no key is configured or stored and no credentials exist.
     *
     * @return 'configured'|'unusable'|'existing'|'created'
     * @throws CredentialKeyException when the key is missing for saved credentials or cannot be used.
     */
    public static function ensure(Database $db, array $config): string
    {
        if (trim(self::configured($config)) !== '') {
            return self::store($db, $config)->available() ? 'configured' : 'unusable';
        }
        $path = self::path($config);
        if (self::exists($path)) {
            return self::verify($db, $config, 'existing');
        }
        if (self::hasCredentials($db)) {
            throw new CredentialKeyException(self::missingMessage());
        }
        $created = self::create($path);
        return self::verify($db, $config, $created ? 'created' : 'existing');
    }

    public static function describe(string $outcome): string
    {
        return match ($outcome) {
            'configured' => 'Using the configured credential encryption key.',
            'unusable' => 'The configured credential encryption key cannot be used, so credential storage stays off. No key file was created.',
            'created' => 'Created the credential encryption key in ' . self::RELATIVE_PATH . '.',
            default => 'Credential encryption key already present in ' . self::RELATIVE_PATH . '.',
        };
    }

    /** @return 'existing'|'created' */
    private static function verify(Database $db, array $config, string $outcome): string
    {
        $store = self::store($db, $config);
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
