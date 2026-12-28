<?php

declare(strict_types=1);

use MorningBrief\Application\App;

require dirname(__DIR__) . '/vendor/autoload.php';

/** @param array<string, mixed>|null $overrides */
function mb_boot(?array $overrides = null): App
{
    $config = require dirname(__DIR__) . '/config/app.php';
    $local = dirname(__DIR__) . '/config/local.php';
    $envName = (string) ($config['env'] ?? '');
    if (is_file($local) && $envName !== 'test') {
        $config = array_replace_recursive($config, require $local);
    }
    if ($overrides !== null) {
        $config = array_replace_recursive($config, $overrides);
    }
    if (($config['key'] ?? '') === '') {
        throw new RuntimeException('APP_KEY is not configured.');
    }
    return new App($config);
}
