<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\ProviderHttp;

/**
 * Two-pass loudness mastering on CloudConvert with fixed FFmpeg arguments.
 * The first job measures the review mix; the second normalises, encodes and re-measures the result.
 */
final class CloudConvertMastering
{
    public const TARGET_LUFS = -19.0;
    public const MAX_TRUE_PEAK = -1.0;
    public const CREDITS = ['measure' => 1, 'master' => 2];
    private const MAX_DOWNLOAD = 80_000_000;

    public function __construct(private readonly ProviderHttp $http = new ProviderHttp(), private readonly ?string $mock = null)
    {
    }

    public static function fromConfig(array $config): self
    {
        $mock = ProviderHttp::mockUrl($config, 'cloudconvert');
        return $mock === null ? new self() : new self(new ProviderHttp(null, true), $mock);
    }

    public function isMock(): bool
    {
        return $this->mock !== null;
    }

    public function base(string $region): string
    {
        return $this->mock ?? match ($region) {
            'eu-central' => 'https://eu-central.api.cloudconvert.com/v2',
            'us-east' => 'https://us-east.api.cloudconvert.com/v2',
            default => 'https://api.cloudconvert.com/v2',
        };
    }

    public static function measureArguments(): string
    {
        return '-hide_banner -i /input/source/mix.mp3 -af aformat=channel_layouts=mono,loudnorm=I=-19:TP=-2:LRA=11:print_format=json -ac 1 -ar 8000 /output/measured.wav';
    }

    /** @param array<string, float> $m */
    public static function masterArguments(array $m): string
    {
        $n = static fn (string $k, float $lo, float $hi): string => number_format(max($lo, min($hi, $m[$k])), 2, '.', '');
        $lra = number_format(max(11.0, min(50.0, ceil($m['input_lra'] + 1))), 0, '.', '');
        $filter = 'aformat=channel_layouts=mono,loudnorm=I=-19:TP=-2:LRA=' . $lra
            . ':measured_I=' . $n('input_i', -99, 0)
            . ':measured_TP=' . $n('input_tp', -99, 99)
            . ':measured_LRA=' . $n('input_lra', 0, 99)
            . ':measured_thresh=' . $n('input_thresh', -99, 0)
            . ':offset=' . $n('target_offset', -99, 99)
            . ':linear=true,aresample=44100,alimiter=limit=0.79:level=false:latency=true';
        return '-hide_banner -i /input/source/mix.mp3 -af ' . $filter . ' -ac 1 -ar 44100 -c:a libmp3lame -b:a 96k -map_metadata -1 -id3v2_version 0 -write_xing 0 /output/master.mp3';
    }

    public static function verifyArguments(): string
    {
        return '-hide_banner -xerror -i /input/master/master.mp3 -af silencedetect=n=-50dB:d=3,ebur128=peak=true:framelog=quiet -ac 1 -ar 8000 /output/verified.wav';
    }

    /** @param array<string, float>|null $measured */
    public static function job(string $phase, string $tag, ?array $measured = null): array
    {
        $command = static fn (string $input, string $args, bool $capture): array => [
            'operation' => 'command', 'input' => $input, 'engine' => 'ffmpeg', 'command' => 'ffmpeg',
            'arguments' => $args, 'capture_output' => $capture, 'timeout' => 300,
        ];
        $tasks = ['source' => ['operation' => 'import/upload']];
        if ($phase === 'measure') {
            $tasks['measure'] = $command('source', self::measureArguments(), true);
        } else {
            $tasks['master'] = $command('source', self::masterArguments((array) $measured), false);
            $tasks['verify'] = $command('master', self::verifyArguments(), true);
            $tasks['export'] = ['operation' => 'export/url', 'input' => 'master'];
        }
        return ['tasks' => $tasks, 'tag' => $tag];
    }

    /** @return array{status:int,job:array<string,mixed>,sent:bool,message:string} */
    public function create(#[\SensitiveParameter] string $key, string $region, array $job): array
    {
        return $this->api($key, 'POST', $this->base($region) . '/jobs', (string) json_encode($job, JSON_UNESCAPED_SLASHES));
    }

    public function show(#[\SensitiveParameter] string $key, string $region, string $id): array
    {
        return $this->api($key, 'GET', $this->base($region) . '/jobs/' . rawurlencode($id), null);
    }

    public function delete(#[\SensitiveParameter] string $key, string $region, string $id): void
    {
        $this->http->call('DELETE', $this->base($region) . '/jobs/' . rawurlencode($id), ['Authorization' => 'Bearer ' . $key], null, 8);
    }

    private function api(#[\SensitiveParameter] string $key, string $method, string $url, ?string $body): array
    {
        $r = $this->http->call($method, $url, ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json', 'Accept' => 'application/json'], $body, 20, 8_000_000);
        $json = json_decode($r['body'], true);
        return ['status' => $r['status'], 'job' => is_array($json['data'] ?? null) ? $json['data'] : [], 'sent' => $r['sent'], 'message' => self::errorMessage($r['status'], is_array($json) ? $json : [], $key)];
    }

    /** CloudConvert's own error code and message when it sent them, cleaned of anything secret. */
    public static function errorMessage(int $status, array $json = [], #[\SensitiveParameter] string $key = ''): string
    {
        if ($status >= 400) {
            $detail = self::detail($json, $key);
            if ($detail !== '') {
                return 'CloudConvert answered HTTP ' . $status . ' (' . $detail . ').';
            }
        }
        return match (true) {
            $status === 0 => 'CloudConvert could not be reached from this server.',
            $status === 401 => 'CloudConvert rejected the saved API key.',
            $status === 402 => 'CloudConvert needs more credits.',
            $status === 403 => 'CloudConvert refused this request (HTTP 403) without giving a reason.',
            $status === 404 => 'CloudConvert could not find that job.',
            $status === 422 => 'CloudConvert refused the mastering job.',
            $status === 429 => 'CloudConvert is rate limiting this account.',
            $status >= 400 => 'CloudConvert answered with HTTP ' . $status . '.',
            default => '',
        };
    }

    /** The code and message of a failed task inside a job. */
    public static function jobError(array $job, #[\SensitiveParameter] string $key = ''): string
    {
        foreach ($job['tasks'] ?? [] as $task) {
            if (is_array($task) && ($task['status'] ?? '') === 'error' && ($d = self::detail($task, $key)) !== '') {
                return $d;
            }
        }
        return '';
    }

    private static function detail(array $e, #[\SensitiveParameter] string $key): string
    {
        $code = is_string($e['code'] ?? null) && preg_match('/^[A-Z][A-Z0-9_]{1,47}$/', $e['code']) === 1 ? $e['code'] : '';
        if ($code !== '' && $key !== '' && stripos($key, $code) !== false) {
            $code = '';
        }
        $message = is_string($e['message'] ?? null) ? $e['message'] : '';
        if (is_array($e['errors'] ?? null)) {
            foreach ($e['errors'] as $field => $list) {
                $first = is_array($list) ? reset($list) : $list;
                if (is_string($first)) {
                    $message .= ' ' . (is_string($field) ? $field . ': ' : '') . $first;
                    break;
                }
            }
        }
        $message = self::sanitise($message, $key);
        return trim($code . ($code !== '' && $message !== '' ? ': ' : '') . $message);
    }

    public static function sanitise(string $text, #[\SensitiveParameter] string $key = ''): string
    {
        if ($key !== '') {
            $text = str_ireplace($key, '[removed]', $text);
        }
        $text = mb_scrub($text, 'UTF-8');
        $text = strip_tags($text);
        $text = (string) preg_replace('~https?://\S+~i', '[link]', $text);
        $text = (string) preg_replace('/\b(?:bearer|token|api[_-]?key|key|secret|password|signature)\s*[:=]?\s*[A-Za-z0-9._~+\/=-]{12,}/i', '[removed]', $text);
        $text = (string) preg_replace('~[\w.+-]+@[\w-]+\.[\w.]+~u', '[removed]', $text);
        $text = (string) preg_replace('~[A-Za-z0-9_\-+/=.]{28,}~', '[removed]', $text);
        $text = trim((string) preg_replace('/[\x00-\x1f\x7f\s]+/', ' ', $text), " .");
        return mb_strlen($text) > 140 ? rtrim(mb_substr($text, 0, 139)) . '…' : $text;
    }

    public static function task(array $job, string $name): ?array
    {
        foreach ($job['tasks'] ?? [] as $task) {
            if (is_array($task) && ($task['name'] ?? '') === $name) {
                return $task;
            }
        }
        return null;
    }

    public static function credits(array $job): int
    {
        $sum = 0;
        foreach ($job['tasks'] ?? [] as $task) {
            $sum += is_array($task) ? max(0, (int) ($task['credits'] ?? 0)) : 0;
        }
        return $sum;
    }

    public function upload(array $job, string $path): bool
    {
        $form = self::task($job, 'source')['result']['form'] ?? null;
        if (!is_array($form) || !is_string($form['url'] ?? null) || !$this->trusted($form['url'])) {
            return false;
        }
        $fields = [];
        foreach ((array) ($form['parameters'] ?? []) as $k => $v) {
            if (is_scalar($v)) {
                $fields[(string) $k] = (string) $v;
            }
        }
        $fields['file'] = new \CURLFile($path, 'audio/mpeg', 'mix.mp3');
        $r = $this->http->call('POST', $form['url'], [], $fields, 60);
        return $r['status'] >= 200 && $r['status'] < 400;
    }

    public function download(array $job): ?string
    {
        $url = self::task($job, 'export')['result']['files'][0]['url'] ?? null;
        if (!is_string($url) || !$this->trusted($url)) {
            return null;
        }
        $r = $this->http->call('GET', $url, [], null, 60, self::MAX_DOWNLOAD);
        return $r['status'] === 200 && $r['body'] !== '' ? $r['body'] : null;
    }

    private function trusted(string $url): bool
    {
        if ($this->mock !== null) {
            return str_starts_with($url, $this->mock . '/');
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        return ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['port'])
            && ($host === 'cloudconvert.com' || str_ends_with($host, '.cloudconvert.com'));
    }

    /** @return array<string, float>|null */
    public static function parseMeasurement(string $output): ?array
    {
        if (preg_match('/\{[^{}]*"input_i"[^{}]*\}/', $output, $m) !== 1) {
            return null;
        }
        $json = json_decode($m[0], true);
        $out = [];
        foreach (['input_i', 'input_tp', 'input_lra', 'input_thresh', 'target_offset'] as $k) {
            if (!is_numeric($json[$k] ?? null)) {
                return null;
            }
            $out[$k] = (float) $json[$k];
        }
        return $out['input_i'] > -70 ? $out : null;
    }

    /** @return array{lufs:float,true_peak:float,silence_seconds:float}|null */
    public static function parseVerification(string $output): ?array
    {
        $at = strrpos($output, 'Summary:');
        if ($at === false) {
            return null;
        }
        $summary = substr($output, $at);
        if (preg_match('/I:\s*(-?[\d.]+)\s*LUFS/', $summary, $i) !== 1 || preg_match('/Peak:\s*(-?[\d.]+)\s*dBFS/', $summary, $p) !== 1) {
            return null;
        }
        preg_match_all('/silence_duration:\s*([\d.]+)/', $output, $s);
        return ['lufs' => (float) $i[1], 'true_peak' => (float) $p[1], 'silence_seconds' => round(array_sum(array_map('floatval', $s[1])), 2)];
    }
}
