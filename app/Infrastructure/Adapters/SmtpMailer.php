<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Domain\Security\SsrfGuard;

/** Sends one plain-text email over TLS on port 465 or 587. */
final class SmtpMailer
{
    private const TIMEOUT = 8;

    public function __construct(
        private readonly SsrfGuard $ssrf = new SsrfGuard(),
        private readonly ?\Closure $transport = null,
        private readonly ?int $mockPort = null,
    ) {
    }

    public static function fromConfig(array $config): self
    {
        $mock = (string) ($config['providers']['smtp']['mock_port'] ?? '');
        if (in_array($config['env'] ?? '', ['local', 'test'], true) && preg_match('/^\d{4,5}$/', $mock) === 1) {
            return new self(mockPort: (int) $mock);
        }
        return new self();
    }

    /**
     * @param array{host:string,port:string|int,username:string,from:string,to:string} $o
     * @return array{ok:bool,code:string,message:string}
     */
    public function send(array $o, #[\SensitiveParameter] string $password, string $subject, string $body): array
    {
        $port = (int) $o['port'];
        if (!in_array($port, [465, 587], true) || filter_var($o['from'], FILTER_VALIDATE_EMAIL) === false || filter_var($o['to'], FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'code' => 'smtp_config', 'message' => 'Check the SMTP port, sender and recipient.'];
        }
        $message = self::message($o['from'], $o['to'], $subject, $body);
        try {
            if ($this->transport !== null) {
                $code = (string) ($this->transport)($o, $subject, $body, $message);
            } else {
                $code = $this->deliver($o, $port, $password, $message);
            }
        } catch (\Throwable) {
            $code = 'smtp_unreachable';
        }
        return ['ok' => $code === 'ok', 'code' => $code, 'message' => self::describe($code)];
    }

    public static function describe(string $code): string
    {
        return match ($code) {
            'ok' => 'The SMTP server accepted the email.',
            'smtp_auth' => 'The SMTP server did not accept the username and password.',
            'smtp_tls' => 'A secure TLS connection to the SMTP server could not be made.',
            'smtp_sender' => 'The SMTP server refused the sender address.',
            'smtp_recipient' => 'The SMTP server refused the recipient address.',
            'smtp_rejected' => 'The SMTP server refused the message.',
            'smtp_config' => 'SMTP is not fully set up.',
            default => 'Could not reach the SMTP server from this server.',
        };
    }

    public static function message(string $from, string $to, string $subject, string $body): string
    {
        $subject = trim((string) preg_replace('/[\r\n\x00-\x1f]+/', ' ', $subject));
        $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'From: The Morning Brief <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
        ];
        return implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
    }

    private function deliver(array $o, int $port, #[\SensitiveParameter] string $password, string $message): string
    {
        $host = (string) $o['host'];
        if ($this->mockPort !== null) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $this->mockPort, $errno, $err, self::TIMEOUT);
        } else {
            $ips = $this->ssrf->assertPublicHttpUrl('https://' . $host . '/');
            $ip = array_values(array_filter($ips, static fn (string $i): bool => !str_contains($i, ':')))[0] ?? $ips[0];
            $context = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => true, 'verify_peer_name' => true]]);
            $address = (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;
            $socket = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $address, $errno, $err, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        }
        if ($socket === false) {
            return 'smtp_unreachable';
        }
        stream_set_timeout($socket, self::TIMEOUT);
        $deadline = microtime(true) + 20;
        $read = static function () use ($socket, $deadline): int {
            for ($i = 0; $i < 50 && microtime(true) < $deadline; $i++) {
                $line = fgets($socket, 1024);
                if ($line === false) {
                    break;
                }
                if (($line[3] ?? ' ') !== '-') {
                    return (int) substr($line, 0, 3);
                }
            }
            throw new \RuntimeException('unreachable');
        };
        $send = static function (#[\SensitiveParameter] string $command) use ($socket, $read): int {
            fwrite($socket, $command . "\r\n");
            return $read();
        };
        try {
            if ($read() !== 220 || $send('EHLO morningbrief.local') !== 250) {
                return 'smtp_unreachable';
            }
            if ($port === 587 && $this->mockPort === null) {
                if ($send('STARTTLS') !== 220 || !@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)
                    || $send('EHLO morningbrief.local') !== 250) {
                    return 'smtp_tls';
                }
            }
            if ($send('AUTH PLAIN ' . base64_encode("\0" . $o['username'] . "\0" . $password)) !== 235) {
                return 'smtp_auth';
            }
            if ($send('MAIL FROM:<' . $o['from'] . '>') !== 250) {
                return 'smtp_sender';
            }
            if (!in_array($send('RCPT TO:<' . $o['to'] . '>'), [250, 251], true)) {
                return 'smtp_recipient';
            }
            if ($send('DATA') !== 354) {
                return 'smtp_rejected';
            }
            $data = (string) preg_replace('/^\./m', '..', $message);
            fwrite($socket, $data . ".\r\n");
            if ($read() !== 250) {
                return 'smtp_rejected';
            }
            fwrite($socket, "QUIT\r\n");
            return 'ok';
        } finally {
            fclose($socket);
        }
    }
}
