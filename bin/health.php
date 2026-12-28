<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$app = mb_cli_app();
$result = $app->health->check();
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($result['ok'] ? 0 : 1);
