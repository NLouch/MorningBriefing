<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Domain\Setup\ElevenLabsError;

/** Voices one line with ElevenLabs as 44.1 kHz, 96 kbps MP3. */
final class ElevenLabsSpeech
{
    public const BASE_URL = 'https://api.elevenlabs.io/v1';
    public const FORMAT = 'mp3_44100_96';
    public const MAX_CHARS = 2000;
    private const TIMEOUT = 40;
    private const MAX_BYTES = 8_000_000;

    public function __construct(private readonly ?\Closure $transport = null, private readonly string $baseUrl = self::BASE_URL)
    {
    }

    /** A mocked endpoint is honoured only for local or test environments on the loopback address. */
    public static function fromConfig(array $config): self
    {
        $mock = (string) ($config['providers']['elevenlabs']['mock_url'] ?? '');
        if ($mock !== '' && in_array($config['env'] ?? '', ['local', 'test'], true)
            && preg_match('#^http://127\.0\.0\.1:\d{2,5}(/[a-z0-9/_-]*)?$#', $mock) === 1) {
            return new self(null, rtrim($mock, '/'));
        }
        return new self();
    }

    public function isMock(): bool
    {
        return $this->baseUrl !== self::BASE_URL;
    }

    /** @return array{api:string,path:string,body:array<string,mixed>} */
    public static function request(string $model, string $voice, string $text): array
    {
        $query = '?output_format=' . self::FORMAT;
        if ($model === 'eleven_v4_turbo') {
            return ['api' => 'dialogue_socket', 'path' => '/text-to-dialogue/stream-input' . $query . '&model_id=' . $model . '&language_code=en', 'body' => ['inputs' => [['text' => $text, 'voice_id' => $voice, 'new_turn' => false]]]];
        }
        if (str_starts_with($model, 'eleven_v4')) {
            return ['api' => 'dialogue', 'path' => '/text-to-dialogue' . $query, 'body' => [
                'inputs' => [['text' => $text, 'voice_id' => $voice]],
                'model_id' => $model,
                'language_code' => 'en',
            ]];
        }
        return ['api' => 'speech', 'path' => '/text-to-speech/' . rawurlencode($voice) . $query, 'body' => ['text' => $text, 'model_id' => $model]];
    }

    /** @return array{status:int,headers:array<string,string>,body:string,sent:bool} */
    public function speak(#[\SensitiveParameter] string $key, string $model, string $voice, string $text): array
    {
        $request = self::request($model, $voice, $text);
        if ($this->transport !== null) {
            $r = ($this->transport)($request, $key);
            return ['status' => (int) $r['status'], 'headers' => $r['headers'] ?? [], 'body' => (string) ($r['body'] ?? ''), 'sent' => $r['sent'] ?? true];
        }
        if ($request['api'] === 'dialogue_socket') {
            return $this->socket($key, $request['path'], $voice, $request['body']);
        }
        $headers = [];
        $body = '';
        $ch = curl_init($this->baseUrl . $request['path']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string) json_encode($request['body'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $this->isMock() ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => ['xi-api-key: ' . $key, 'Content-Type: application/json', 'Accept: audio/mpeg'],
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($ok === false) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'sent' => !in_array($errno, [6, 7, 35, 60], true)];
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'sent' => true];
    }

    /** Eleven v4 Turbo is served over the Text to Dialogue WebSocket. */
    private function socket(#[\SensitiveParameter] string $key, string $path, string $voice, array $body): array
    {
        $parts = parse_url($this->baseUrl);
        $tls = $parts['scheme'] === 'https';
        $host = $parts['host'];
        $port = $parts['port'] ?? 443;
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $s = @stream_socket_client(($tls ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $err, 5, STREAM_CLIENT_CONNECT, $context);
        if ($s === false) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'sent' => false];
        }
        $deadline = microtime(true) + self::TIMEOUT;
        stream_set_timeout($s, 15);
        $nonce = base64_encode(random_bytes(16));
        $sent = false;
        $audio = '';
        try {
            fwrite($s, 'GET ' . ($parts['path'] ?? '') . $path . " HTTP/1.1\r\nHost: {$host}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$nonce}\r\nSec-WebSocket-Version: 13\r\nxi-api-key: {$key}\r\n\r\n");
            $head = '';
            while (!str_ends_with($head, "\r\n\r\n")) {
                $head .= $this->read($s, 1, $deadline);
                if (strlen($head) > 16384) {
                    throw new \RuntimeException('head');
                }
            }
            preg_match('#^HTTP/1\.[01] (\d{3})#', $head, $m);
            $status = (int) ($m[1] ?? 0);
            if ($status !== 101) {
                return ['status' => $status >= 400 ? $status : 0, 'headers' => [], 'body' => '', 'sent' => false];
            }
            $accept = base64_encode(sha1($nonce . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            if (stripos($head, $accept) === false) {
                return ['status' => 0, 'headers' => [], 'body' => '', 'sent' => false];
            }
            $this->frame($s, 1, (string) json_encode(['voices' => [$voice]]));
            $sent = true;
            $this->frame($s, 1, (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            $this->frame($s, 1, '{"close_socket":true}');
            $message = '';
            while (true) {
                $h = $this->read($s, 2, $deadline);
                $fin = (ord($h[0]) & 0x80) !== 0;
                $op = ord($h[0]) & 0x0f;
                $len = ord($h[1]) & 0x7f;
                if ($len === 126) {
                    $len = unpack('n', $this->read($s, 2, $deadline))[1];
                } elseif ($len === 127) {
                    $len = unpack('J', $this->read($s, 8, $deadline))[1];
                }
                if ($len < 0 || $len > self::MAX_BYTES) {
                    throw new \RuntimeException('size');
                }
                $mask = (ord($h[1]) & 0x80) ? $this->read($s, 4, $deadline) : null;
                $data = $len > 0 ? $this->read($s, $len, $deadline) : '';
                if ($mask !== null && $len > 0) {
                    $data ^= substr(str_repeat($mask, intdiv($len, 4) + 1), 0, $len);
                }
                if ($op === 9) {
                    $this->frame($s, 10, $data);
                    continue;
                }
                if ($op === 10) {
                    continue;
                }
                if ($op === 8) {
                    throw new \RuntimeException('closed');
                }
                $message .= $data;
                if (strlen($message) > self::MAX_BYTES) {
                    throw new \RuntimeException('size');
                }
                if (!$fin) {
                    continue;
                }
                $json = json_decode($message, true);
                $message = '';
                if (!is_array($json)) {
                    throw new \RuntimeException('json');
                }
                if (is_string($json['error'] ?? null) && $json['error'] !== '') {
                    $code = $json['error'] === 'authentication_required' ? 'invalid_api_key' : $json['error'];
                    $status = in_array($code, ['rate_limit_exceeded', 'concurrent_limit_exceeded', 'system_busy', 'too_many_concurrent_requests'], true) ? 429 : 400;
                    return ['status' => $audio === '' ? $status : 0, 'headers' => [], 'body' => (string) json_encode(['detail' => ['code' => $code, 'message' => (string) ($json['message'] ?? ''), 'param' => (string) ($json['param'] ?? '')]]), 'sent' => true];
                }
                if (is_string($json['audio'] ?? null)) {
                    $audio .= (string) base64_decode($json['audio'], true);
                    if (strlen($audio) > self::MAX_BYTES) {
                        throw new \RuntimeException('size');
                    }
                }
                if (($json['is_final'] ?? false) === true) {
                    return ['status' => 200, 'headers' => ['content-type' => 'audio/mpeg'], 'body' => $audio, 'sent' => true];
                }
            }
        } catch (\RuntimeException) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'sent' => $sent];
        } finally {
            fclose($s);
        }
    }

    private function read($s, int $n, float $deadline): string
    {
        $out = '';
        while (strlen($out) < $n) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('timeout');
            }
            $chunk = fread($s, $n - strlen($out));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('eof');
            }
            $out .= $chunk;
        }
        return $out;
    }

    private function frame($s, int $op, string $data): void
    {
        $len = strlen($data);
        $head = chr(0x80 | $op);
        $head .= $len < 126 ? chr(0x80 | $len) : ($len < 65536 ? chr(0x80 | 126) . pack('n', $len) : chr(0x80 | 127) . pack('J', $len));
        $mask = random_bytes(4);
        $masked = $len > 0 ? $data ^ substr(str_repeat($mask, intdiv($len, 4) + 1), 0, $len) : '';
        $all = $head . $mask . $masked;
        while ($all !== '') {
            $n = @fwrite($s, $all);
            if ($n === false || $n === 0) {
                throw new \RuntimeException('write');
            }
            $all = substr($all, $n);
        }
    }

    public static function errorMessage(int $status, string $body, #[\SensitiveParameter] string $key): string
    {
        if ($status === 0) {
            return 'ElevenLabs could not be reached from this server.';
        }
        $error = ElevenLabsError::parse($body);
        if ($error->isVoice()) {
            return 'ElevenLabs could not use one of the presenter voices. Check the voice IDs in Provider setup.';
        }
        if ($error->isPermission() && $error->permission === null) {
            return 'ElevenLabs accepted the key, but it is missing the text_to_speech permission. Add it to the key in ElevenLabs.';
        }
        $known = $error->message($status, $key);
        if ($known !== null) {
            return $known;
        }
        return match (true) {
            $status === 401 => 'ElevenLabs rejected the saved API key.',
            $status === 402 => 'ElevenLabs needs a paid plan or more credits for this voice or model.',
            $status === 403 => 'ElevenLabs refused access for this key.',
            $status === 404 => 'ElevenLabs could not find the voice or model.',
            $status === 400 || $status === 422 => 'ElevenLabs refused the request. Check that the chosen model supports speech.',
            $status === 429 => 'ElevenLabs is rate limiting this account.',
            default => 'ElevenLabs answered with HTTP ' . $status . '.',
        };
    }
}
