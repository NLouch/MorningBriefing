<?php

declare(strict_types=1);

// Local mock of the Met Office site-specific forecast for previews. Never contacts the Met Office.
require __DIR__ . '/fake-metoffice.php';
header('Content-Type: application/json');
if (is_file(sys_get_temp_dir() . '/fake-metoffice-fail') || empty($_SERVER['HTTP_APIKEY'])) {
    http_response_code(401);
    exit('{}');
}
echo json_encode(fake_metoffice_hourly(new DateTimeImmutable('now', new DateTimeZone('UTC'))));
