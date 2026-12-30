<?php

declare(strict_types=1);

$env = static function (string $key, ?string $default = null): ?string {
    $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
    if ($value === false || $value === null || $value === '') {
        return $default;
    }
    return (string) $value;
};

$root = dirname(__DIR__);

return [
    'root' => $root,
    'env' => $env('APP_ENV', 'production'),
    'mode' => $env('APP_MODE', 'production'),
    'debug' => $env('APP_DEBUG', '0') === '1',
    'url' => rtrim((string) $env('APP_URL', 'http://127.0.0.1:8080'), '/'),
    'base_path' => rtrim((string) $env('APP_BASE_PATH', ''), '/'),
    'key' => (string) $env('APP_KEY', ''),
    'timezone' => $env('APP_TIMEZONE', 'Europe/London'),
    'adapter_mode' => $env('ADAPTER_MODE', 'live'),
    'auto_publish' => false,
    'db' => [
        'dsn' => (string) $env('DB_DSN', ''),
        'user' => (string) $env('DB_USER', ''),
        'password' => (string) $env('DB_PASSWORD', ''),
    ],
    'paths' => [
        'public' => $root . '/public',
        'storage' => $root . '/storage',
        'config' => $root . '/config',
        'views' => $root . '/resources/views',
        'migrations' => $root . '/database/migrations',
        'fixtures' => $root . '/resources/fixtures/feeds',
    ],
    'session' => [
        'name' => 'mb_session',
        'idle_seconds' => 60 * 60 * 8,
        'absolute_seconds' => 60 * 60 * 24 * 7,
    ],
    'security' => [
        'password_min' => 12,
        'login_max_attempts' => 8,
        'login_window_seconds' => 15 * 60,
    ],
    'providers' => [
        'openai' => [
            'api_key' => (string) $env('OPENAI_API_KEY', ''),
            'base_url' => (string) $env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            // Ignored outside local and test environments.
            'mock_url' => (string) $env('OPENAI_MOCK_URL', ''),
            'research_model' => (string) $env('OPENAI_RESEARCH_MODEL', ''),
            'script_model' => (string) $env('OPENAI_SCRIPT_MODEL', ''),
            'image_model' => (string) $env('OPENAI_IMAGE_MODEL', ''),
        ],
        'elevenlabs' => [
            'api_key' => (string) $env('ELEVENLABS_API_KEY', ''),
            'model' => (string) $env('ELEVENLABS_MODEL', ''),
            // Ignored outside local and test environments.
            'mock_url' => (string) $env('ELEVENLABS_MOCK_URL', ''),
        ],
        'brave' => [
            'api_key' => (string) $env('BRAVE_SEARCH_API_KEY', ''),
        ],
        'metoffice' => [
            'api_key' => (string) $env('METOFFICE_API_KEY', ''),
            'latitude' => (string) $env('METOFFICE_LATITUDE', ''),
            'longitude' => (string) $env('METOFFICE_LONGITUDE', ''),
            // Ignored outside local and test environments.
            'mock_url' => (string) $env('METOFFICE_MOCK_URL', ''),
        ],
        'cloudconvert' => [
            'api_key' => (string) $env('CLOUDCONVERT_API_KEY', ''),
            'region' => (string) $env('CLOUDCONVERT_REGION', 'eu-central'),
            // Ignored outside local and test environments.
            'mock_url' => (string) $env('CLOUDCONVERT_MOCK_URL', ''),
        ],
        'transloadit' => [
            'key' => (string) $env('TRANSLOADIT_KEY', ''),
            'secret' => (string) $env('TRANSLOADIT_SECRET', ''),
        ],
        'smtp' => [
            'host' => (string) $env('SMTP_HOST', ''),
            'port' => (int) $env('SMTP_PORT', '587'),
            'username' => (string) $env('SMTP_USERNAME', ''),
            'password' => (string) $env('SMTP_PASSWORD', ''),
            'from' => (string) $env('SMTP_FROM', ''),
            'to' => (string) $env('NOTIFY_TO', ''),
            'mock_port' => (string) $env('SMTP_MOCK_PORT', ''),
        ],
    ],
    'credentials' => [
        'encryption_key' => (string) $env('CREDENTIAL_ENCRYPTION_KEY', ''),
    ],
    'backup' => [
        'encryption_key' => (string) $env('BACKUP_ENCRYPTION_KEY', ''),
        'offhost_destination' => (string) $env('BACKUP_OFFHOST_DESTINATION', ''),
    ],
];
