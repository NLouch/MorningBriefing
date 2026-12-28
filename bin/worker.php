<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$max = 120;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--max-seconds=')) {
        $max = (int) substr($arg, 14);
    }
}
$app = mb_cli_app();
$processed = $app->worker->run($max);
echo json_encode(['processed' => $processed], JSON_UNESCAPED_SLASHES) . PHP_EOL;
