<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$app = mb_cli_app();
$manifest = $app->backup->create();
echo json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
