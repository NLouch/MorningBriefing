<?php

declare(strict_types=1);

// Local mock of the ElevenLabs speech API for previews. Never contacts ElevenLabs.
require __DIR__ . '/fake-elevenlabs.php';

$dir = sys_get_temp_dir() . '/fake-elevenlabs';
@mkdir($dir);
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET' && str_ends_with($path, '/v2/voices')) {
    header('Content-Type: application/json');
    file_put_contents($dir . '/voice-list.log', $method . ' ' . ($_SERVER['REQUEST_URI'] ?? '') . "\n", FILE_APPEND);
    if (is_file($dir . '/missing-voices-read')) {
        http_response_code(401);
        echo json_encode(['detail' => ['type' => 'authentication_error', 'code' => 'unauthorized', 'status' => 'missing_permissions', 'message' => 'The API key you used is missing the permission voices_read to execute this operation.']]);
        exit;
    }
    $token = (string) ($_GET['next_page_token'] ?? '');
    $page = $token === 'page-2'
        ? ['voices' => [['voice_id' => 'vbPreviewVoice02', 'name' => 'Ben Preview', 'category' => 'cloned', 'labels' => ['accent' => 'British', 'gender' => 'male']]], 'has_more' => false, 'next_page_token' => null]
        : ['voices' => [['voice_id' => 'vaPreviewVoice01', 'name' => 'Ann Preview', 'category' => 'premade', 'labels' => ['accent' => 'British', 'gender' => 'female', 'age' => 'middle_aged']]], 'has_more' => true, 'next_page_token' => 'page-2'];
    echo json_encode($page);
    exit;
}

$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$text = (string) ($body['inputs'][0]['text'] ?? $body['text'] ?? '');
$voice = (string) ($body['inputs'][0]['voice_id'] ?? basename($path));
$count = (int) @file_get_contents($dir . '/count') + 1;
file_put_contents($dir . '/count', (string) $count);
$failAt = (int) @file_get_contents($dir . '/fail-at');
if ($failAt > 0 && $count >= $failAt) {
    http_response_code(401);
    header('Content-Type: application/json');
    exit(json_encode(['detail' => ['code' => 'quota_exceeded', 'message' => 'mock']]));
}
usleep(400_000);
header('Content-Type: audio/mpeg');
header('character-cost: ' . mb_strlen($text));
header('request-id: mock' . $count);
echo fake_elevenlabs_audio($voice, $text);
