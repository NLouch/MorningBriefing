<?php

declare(strict_types=1);

use MorningBrief\Http\Request;

require dirname(__DIR__) . '/app/bootstrap.php';

try {
    $app = mb_boot();
    $request = Request::fromGlobals((string) $app->config['base_path']);
    $app->handle($request)->send();
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'The newsroom is unavailable.';
}
