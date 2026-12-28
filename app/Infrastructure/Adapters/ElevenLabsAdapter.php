<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

final class ElevenLabsAdapter extends AbstractLiveAdapter
{
    public function identity(): string
    {
        return 'elevenlabs';
    }

    public function validateConfig(): array
    {
        $errors = [];
        if (!$this->credentialsPresent()) {
            $errors[] = 'ElevenLabs API key is missing.';
        }
        if ($this->modelId === '') {
            $errors[] = 'ElevenLabs model ID is not configured.';
        }
        return $errors;
    }

    public function capabilities(): array
    {
        return ['tts' => true, 'voice_list' => true, 'paid_preview' => true];
    }

    public function estimateCost(array $request): ?int
    {
        return null;
    }

    public function execute(array $request, string $idempotencyKey): AdapterResult
    {
        $blocked = $this->requireReady($request + ['paid' => true], true);
        if ($blocked) {
            return $blocked;
        }
        $voiceId = (string) ($request['voice_id'] ?? '');
        $text = (string) ($request['spoken_text'] ?? '');
        if ($voiceId === '' || $text === '') {
            return AdapterResult::blocked('bad_request', 'Voice ID and spoken text are required.');
        }
        $payload = json_encode([
            'text' => $text,
            'model_id' => $this->modelId,
        ], JSON_UNESCAPED_SLASHES);
        $response = $this->http->request(
            'POST',
            'https://api.elevenlabs.io/v1/text-to-speech/' . rawurlencode($voiceId),
            [
                'xi-api-key' => $this->apiKey,
                'Content-Type' => 'application/json',
                'Accept' => 'audio/mpeg',
            ],
            $payload ?: '{}',
            false
        );
        if ($response['status'] >= 400) {
            return AdapterResult::blocked('elevenlabs_http_' . $response['status'], 'ElevenLabs request failed.');
        }
        return new AdapterResult(true, [
            'audio_bytes' => $response['body'],
            'content_type' => $response['headers']['content-type'] ?? 'audio/mpeg',
        ], ['characters' => mb_strlen($text)], null, null, $response['headers']['request-id'] ?? $idempotencyKey);
    }
}
