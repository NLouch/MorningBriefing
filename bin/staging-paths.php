<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use MorningBrief\Deploy\StagingPaths;

$holding = $argv[1] ?? '';
try {
    $paths = StagingPaths::fromHoldingPath($holding);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}

foreach ($paths as $key => $value) {
    echo $key . '=' . $value . PHP_EOL;
}
