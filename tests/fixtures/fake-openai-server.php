<?php

declare(strict_types=1);

// Local mock of the OpenAI Responses API for previews. Never contacts OpenAI.
require __DIR__ . '/fake-openai.php';

$dir = sys_get_temp_dir() . '/fake-openai';
@mkdir($dir);
header('Content-Type: application/json');
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_ends_with($path, '/images/generations')) {
    if (is_file($dir . '/fail-image')) {
        http_response_code(400);
        exit(json_encode(['error' => ['code' => 'moderation_blocked']]));
    }
    sleep(2);
    exit(json_encode(fake_openai_image()));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_ends_with($path, '/responses')) {
    if (is_file($dir . '/fail')) {
        http_response_code(401);
        exit(json_encode(['error' => ['code' => 'invalid_api_key']]));
    }
    $payload = json_decode((string) file_get_contents('php://input'), true);
    $id = 'resp_mock_' . bin2hex(random_bytes(6));
    file_put_contents($dir . '/' . $id . '.json', json_encode(['payload' => $payload, 'ready' => time() + 6]));
    exit(json_encode(['id' => $id, 'status' => 'queued']));
}
if (preg_match('#/responses/(resp_mock_[0-9a-f]+)$#', $path, $m) === 1 && is_file($dir . '/' . $m[1] . '.json')) {
    $saved = json_decode((string) file_get_contents($dir . '/' . $m[1] . '.json'), true);
    if (time() < $saved['ready']) {
        exit(json_encode(['id' => $m[1], 'status' => 'in_progress']));
    }
    exit(json_encode(fake_openai_completed($m[1], fake_openai_output($saved['payload']))));
}
http_response_code(404);
echo json_encode(['error' => ['code' => 'not_found']]);
