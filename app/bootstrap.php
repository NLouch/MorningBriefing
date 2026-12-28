<?php

declare(strict_types=1);

use MorningBrief\Application\App;
use MorningBrief\Env;

$mbRoot = dirname(__DIR__);
require $mbRoot . '/vendor/autoload.php';

/** @param array<string, mixed>|null $overrides */
function mb_boot(?array $overrides = null): App
{
    $root = dirname(__DIR__);
    $envName = (string) ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV') ?: '');
    if ($envName !== 'test') {
        Env::loadAppFiles($root);
    }
    $config = require $root . '/config/app.php';
    $local = $root . '/config/local.php';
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
