<?php

declare(strict_types=1);

use MorningBrief\Http\Request;

$appRoot = mb_public_app_root();
require $appRoot . '/app/bootstrap.php';

try {
    $app = mb_boot();
    $request = Request::fromGlobals((string) $app->config['base_path']);
    $app->handle($request)->send();
} catch (Throwable $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'The newsroom is unavailable.';
}

function mb_public_app_root(): string
{
    $fromEnv = getenv('MB_APP_ROOT');
    if (is_string($fromEnv) && $fromEnv !== '' && is_file($fromEnv . '/app/bootstrap.php')) {
        return $fromEnv;
    }
    $marker = __DIR__ . '/app-root.php';
    if (is_file($marker)) {
        $root = require $marker;
        if (is_string($root) && $root !== '' && is_file($root . '/app/bootstrap.php')) {
            return $root;
        }
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'The newsroom is unavailable.';
        exit;
    }
    return dirname(__DIR__);
}
