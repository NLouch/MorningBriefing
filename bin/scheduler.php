<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$app = mb_cli_app();
$ignoreTime = in_array('--ignore-time', $argv, true);
$created = $ignoreTime ? $app->scheduler->tickIgnoringTime() : $app->scheduler->tick();
echo json_encode(['created' => $created], JSON_UNESCAPED_SLASHES) . PHP_EOL;
