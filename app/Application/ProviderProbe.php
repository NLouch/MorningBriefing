<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Security\SsrfGuard;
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
                'cloudconvert' => $this->status($this->get($this->cloudConvertBase() . '/users/me', ['Authorization' => 'Bearer ' . $key])),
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
    private function elevenLabs(string $key): array
    {
        $headers = ['xi-api-key' => $key];
        $result = $this->status($this->get('https://api.elevenlabs.io/v1/models', $headers));
        if (!$result['ok']) {
            return $result;
        }
        $failed = [];
        foreach ($this->setup->voices() as $slot => $voice) {
            if ($voice === null) {
                continue;
            }
            $ok = $this->get('https://api.elevenlabs.io/v1/voices/' . rawurlencode((string) $voice['external_voice_id']), $headers) === 200;
            $this->setup->markVoice((int) $voice['id'], $ok);
            if (!$ok) {
                $failed[] = $slot;
            }
        }
        return $failed === []
            ? ['ok' => true, 'message' => 'Connected. The key works and any chosen voices were found.']
            : ['ok' => false, 'message' => 'The key works, but Presenter ' . implode(' and ', $failed) . ' voice was not found.'];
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
        $ips = $this->ssrf->assertPublicHttpUrl($url);
        if ($this->transport !== null) {
            return (int) ($this->transport)($url, $headers);
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $ip = $this->pickIp($ips);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        $received = 0;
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
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$received): int {
                $received += strlen($chunk);
                return $received > 2_000_000 ? 0 : strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status === 0) {
            throw new \RuntimeException('unreachable');
        }
        return $status;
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
