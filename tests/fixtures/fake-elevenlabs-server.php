<?php

declare(strict_types=1);

// Local mock of the ElevenLabs speech API for previews. Never contacts ElevenLabs.
require __DIR__ . '/fake-elevenlabs.php';

$dir = sys_get_temp_dir() . '/fake-elevenlabs';
@mkdir($dir);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$text = (string) ($body['inputs'][0]['text'] ?? $body['text'] ?? '');
$voice = (string) ($body['inputs'][0]['voice_id'] ?? basename((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH)));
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
