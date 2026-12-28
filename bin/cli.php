<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

function mb_cli_app(): MorningBrief\Application\App
{
    return mb_boot();
}
