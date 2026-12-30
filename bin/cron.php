<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$seconds = MorningBrief\Application\AutomationService::TICK_SECONDS;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--max-seconds=')) {
        $seconds = (int) substr($arg, 14);
    }
}
$app = mb_cli_app();
echo json_encode($app->automation->tick($seconds), JSON_UNESCAPED_SLASHES) . PHP_EOL;
