<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$app = mb_cli_app();
$requeued = $app->synthesise->requeueBlocked();
echo json_encode(['requeued' => $requeued], JSON_UNESCAPED_SLASHES) . PHP_EOL;
