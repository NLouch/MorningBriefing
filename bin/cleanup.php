<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$app = mb_cli_app();
echo json_encode($app->cleanup->run(), JSON_UNESCAPED_SLASHES) . PHP_EOL;
