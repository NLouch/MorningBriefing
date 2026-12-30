<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Security\SsrfGuard;
use MorningBrief\Domain\Setup\ElevenLabsError;
use MorningBrief\Domain\Setup\Providers;

/**
 * Read-only connection checks, run only when the owner presses a test button.
 * Results carry fixed wording, so no response body or secret is shown.
 */
final class ProviderProbe
{
    /** @var array<string, string> */
    public const DESCRIPTIONS = [
        'research' => 'Reads the chosen model on OpenAI without generating anything.',
        'script' => 'Reads the chosen model on OpenAI without generating anything.',
        'image' => 'Reads the chosen image model on OpenAI. Read-only; starts no generation.',
        'tts' => 'Reads your ElevenLabs account and both presenter voices. Read-only; starts no generation.',
        'cloudconvert' => 'Reads your CloudConvert account. Read-only; starts no generation.',
        'weather' => 'Fetches one forecast for your weather location. This uses one of the 360 free calls per day.',
        'smtp' => 'Signs in to the SMTP server over TLS without sending mail.',
    ];

    /** @var array<string, string> */
    public const UNTESTED = [
        'search' => 'No test is offered because every Brave Search request is billed.',
        'transloadit' => 'No read-only Transloadit test is offered here.',
    ];

    private const TIMEOUT = 6;

    public function __construct(
        private readonly SetupService $setup,
        private readonly SsrfGuard $ssrf = new SsrfGuard(),
        private readonly ?\Closure $transport = null,
        private readonly ?\Closure $smtpTransport = null,
    ) {
    }

    /** @return array{ok:bool,message:string} */
    public function run(string $role): array
    {
        if (!isset(self::DESCRIPTIONS[$role])) {
            return ['ok' => false, 'message' => self::UNTESTED[$role] ?? 'No test is available.'];
        }
        $key = $this->setup->credential(Providers::ROLES[$role]['credentials'][0]);
        if ($key === null) {
            return ['ok' => false, 'message' => 'Save the credential first.'];
        }
        try {
            return match ($role) {
                'research', 'script', 'image' => $this->openAi($role, $key),
                'tts' => $this->elevenLabs($key),
                'cloudconvert' => $this->cloudConvert($key),
                'weather' => $this->weather($key),
                'smtp' => $this->smtp($key),
            };
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'Could not reach the provider from this server.'];
        }
    }

    /** @return array{ok:bool,message:string} */
    private function openAi(string $role, string $key): array
    {
        $model = $this->setup->model($role);
        $headers = ['Authorization' => 'Bearer ' . $key];
        if ($model === '') {
            return $this->status($this->get('https://api.openai.com/v1/models', $headers));
        }
        $status = $this->get('https://api.openai.com/v1/models/' . rawurlencode($model), $headers);
        if ($status === 404) {
            return ['ok' => false, 'message' => 'OpenAI accepted the key but this account cannot see that model ID.'];
        }
        $result = $this->status($status);
        return $result['ok'] ? ['ok' => true, 'message' => 'Connected. The key works and the model is available.'] : $result;
    }

    /** @return array{ok:bool,message:string} */
    private function elevenLabs(#[\SensitiveParameter] string $key): array
    {
        $headers = ['xi-api-key' => $key, 'Accept' => 'application/json'];
        $base = 'https://api.elevenlabs.io';
        $voices = array_filter($this->setup->voices());
        [$status, $body] = $this->request($base . '/v1/models', $headers, true);
        $modelsChecked = $status >= 200 && $status < 300;
        if (!$modelsChecked) {
            $error = ElevenLabsError::parse($body);
            if (!$error->isPermission() || !in_array($error->permission, [null, 'models_read'], true)) {
                return $this->elevenLabsFailure($status, $error, $key);
            }
            if ($voices === []) {
                [$status, $body] = $this->request($base . '/v2/voices?page_size=1', $headers, true);
                if ($status < 200 || $status >= 300) {
                    return $this->elevenLabsFailure($status, ElevenLabsError::parse($body), $key);
                }
            }
        }
        $failed = [];
        foreach ($voices as $slot => $voice) {
            [$status, $body] = $this->request($base . '/v1/voices/' . rawurlencode((string) $voice['external_voice_id']), $headers, true);
            if ($status === 200) {
                $this->setup->markVoice((int) $voice['id'], true);
                continue;
            }
            $error = ElevenLabsError::parse($body);
            $missing = $error->isVoice() || $status === 404 || ($error->code === '' && $status === 400);
            if ($error->isPermission() || !$missing) {
                return $this->elevenLabsFailure($status, $error, $key);
            }
            $this->setup->markVoice((int) $voice['id'], false);
            $failed[] = $slot;
        }
        if ($failed !== []) {
            return ['ok' => false, 'message' => 'The key works, but Presenter ' . implode(' and ', $failed) . ' voice was not found.'];
        }
        return ['ok' => true, 'message' => $modelsChecked
            ? 'Connected. The key works and any chosen voices were found.'
            : 'Connected. The key works with voices. It cannot read models, which this app does not need.'];
    }

    /** @return array{ok:bool,message:string} */
    private function elevenLabsFailure(int $status, ElevenLabsError $error, #[\SensitiveParameter] string $key): array
    {
        $message = $error->message($status, $key);
        if ($message !== null) {
            return ['ok' => false, 'message' => $message];
        }
        if ($status === 403) {
            return ['ok' => false, 'message' => 'ElevenLabs refused access. Check whether the key has an IP allowlist that leaves out this server.'];
        }
        return $this->status($status);
    }

    /** @return array{ok:bool,message:string} */
    private function weather(#[\SensitiveParameter] string $key): array
    {
        $location = WeatherService::location($this->setup->weather());
        if ($location === null) {
            return ['ok' => false, 'message' => 'Save a weather location first.'];
        }
        $status = $this->get(\MorningBrief\Infrastructure\Adapters\MetOfficeForecast::BASE_URL . \MorningBrief\Infrastructure\Adapters\MetOfficeForecast::path($location['latitude'], $location['longitude']), ['apikey' => $key, 'Accept' => 'application/json']);
        return $this->status($status);
    }

    private function cloudConvert(#[\SensitiveParameter] string $key): array
    {
        [$status, $body] = $this->request($this->cloudConvertBase() . '/users/me', ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'], true);
        $json = json_decode($body, true);
        if ($status >= 400 && is_array($json) && (isset($json['code']) || isset($json['message']))) {
            return ['ok' => false, 'message' => \MorningBrief\Infrastructure\Adapters\CloudConvertMastering::errorMessage($status, $json, $key)];
        }
        return $this->status($status);
    }

    private function cloudConvertBase(): string
    {
        return match ($this->setup->options('assembler')['region']) {
            'eu-central' => 'https://eu-central.api.cloudconvert.com/v2',
            'us-east' => 'https://us-east.api.cloudconvert.com/v2',
            default => 'https://api.cloudconvert.com/v2',
        };
    }

    /** @return array{ok:bool,message:string} */
    private function status(int $status): array
    {
        return match (true) {
            $status >= 200 && $status < 300 => ['ok' => true, 'message' => 'Connected. The credential was accepted.'],
            $status === 401 || $status === 403 => ['ok' => false, 'message' => 'The provider rejected this credential, or it lacks read permission.'],
            $status === 429 => ['ok' => false, 'message' => 'The provider is rate limiting this account. Try again later.'],
            default => ['ok' => false, 'message' => 'The provider answered with HTTP ' . $status . '.'],
        };
    }

    /** @param array<string, string> $headers */
    private function get(string $url, #[\SensitiveParameter] array $headers): int
    {
        return $this->request($url, $headers)[0];
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, string} The status and, when asked, the start of the body.
     */
    private function request(string $url, #[\SensitiveParameter] array $headers, bool $keepBody = false): array
    {
        $ips = $this->ssrf->assertPublicHttpUrl($url);
        if ($this->transport !== null) {
            $fake = ($this->transport)($url, $headers);
            return is_array($fake) ? [(int) $fake[0], (string) ($fake[1] ?? '')] : [(int) $fake, ''];
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $ip = $this->pickIp($ips);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        $received = 0;
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_RESOLVE => [$host . ':443:' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$received, &$body, $keepBody): int {
                $received += strlen($chunk);
                if ($keepBody && strlen($body) < 16_384) {
                    $body .= substr($chunk, 0, 16_384 - strlen($body));
                }
                return $received > 2_000_000 ? 0 : strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status === 0) {
            throw new \RuntimeException('unreachable');
        }
        return [$status, $status >= 300 ? $body : ''];
    }

    /** @param list<string> $ips */
    private function pickIp(array $ips): string
    {
        foreach ($ips as $ip) {
            if (!str_contains($ip, ':')) {
                return $ip;
            }
        }
        return $ips[0];
    }

    /** @return array{ok:bool,message:string} */
    private function smtp(#[\SensitiveParameter] string $password): array
    {
        $o = $this->setup->options('notify');
        $port = (int) $o['port'];
        if ($o['host'] === '' || $o['username'] === '' || !in_array($port, [465, 587], true)) {
            return ['ok' => false, 'message' => 'Save the SMTP host, username and port 465 or 587 first.'];
        }
        $ip = $this->pickIp($this->ssrf->assertPublicHttpUrl('https://' . $o['host'] . '/'));
        $ok = ($this->smtpTransport ?? $this->smtpLogin(...))($o['host'], $ip, $port, $o['username'], $password);
        return $ok
            ? ['ok' => true, 'message' => 'Signed in to the SMTP server. No mail was sent.']
            : ['ok' => false, 'message' => 'The SMTP server did not accept this username and password.'];
    }

    private function smtpLogin(string $host, string $ip, int $port, string $user, #[\SensitiveParameter] string $password): bool
    {
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => true, 'verify_peer_name' => true]]);
        $address = (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;
        $socket = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $address, $errno, $err, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new \RuntimeException('unreachable');
        }
        stream_set_timeout($socket, self::TIMEOUT);
        $read = static function () use ($socket): int {
            $code = 0;
            for ($i = 0; $i < 50; $i++) {
                $line = fgets($socket, 1024);
                if ($line === false) {
                    throw new \RuntimeException('unreachable');
                }
                $code = (int) substr($line, 0, 3);
                if (($line[3] ?? ' ') !== '-') {
                    return $code;
                }
            }
            return $code;
        };
        $send = static function (#[\SensitiveParameter] string $command) use ($socket, $read): int {
            fwrite($socket, $command . "\r\n");
            return $read();
        };
        try {
            if ($read() !== 220 || $send('EHLO morningbrief.local') !== 250) {
                throw new \RuntimeException('unreachable');
            }
            if ($port === 587) {
                if ($send('STARTTLS') !== 220 || !@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)
                    || $send('EHLO morningbrief.local') !== 250) {
                    throw new \RuntimeException('tls');
                }
            }
            $ok = $send('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $password)) === 235;
            fwrite($socket, "QUIT\r\n");
            return $ok;
        } finally {
            fclose($socket);
        }
    }
}
