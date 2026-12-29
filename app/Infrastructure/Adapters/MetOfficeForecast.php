<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\ProviderHttp;

/** Met Office Weather DataHub Global Spot hourly forecast. */
final class MetOfficeForecast
{
    public const BASE_URL = 'https://data.hub.api.metoffice.gov.uk/sitespecific/v0';
    public const ATTRIBUTION = 'Powered by Met Office data';
    public const SOURCE_URL = 'https://www.metoffice.gov.uk/';
    public const PRODUCT = 'Met Office Weather DataHub Global Spot (site-specific forecast)';
    public const PLAN = 'Free plan: up to 360 calls per day. No charge per call.';

    private const CODES = [
        -1 => 'a trace of rain', 0 => 'clear', 1 => 'sunny', 2 => 'partly cloudy', 3 => 'partly cloudy', 5 => 'mist', 6 => 'fog',
        7 => 'cloudy', 8 => 'overcast', 9 => 'light rain showers', 10 => 'light rain showers', 11 => 'drizzle', 12 => 'light rain',
        13 => 'heavy rain showers', 14 => 'heavy rain showers', 15 => 'heavy rain', 16 => 'sleet showers', 17 => 'sleet showers', 18 => 'sleet',
        19 => 'hail showers', 20 => 'hail showers', 21 => 'hail', 22 => 'light snow showers', 23 => 'light snow showers', 24 => 'light snow',
        25 => 'heavy snow showers', 26 => 'heavy snow showers', 27 => 'heavy snow', 28 => 'thundery showers', 29 => 'thundery showers', 30 => 'thunder',
    ];

    public function __construct(private readonly ProviderHttp $http = new ProviderHttp(), private readonly string $base = self::BASE_URL)
    {
    }

    public static function fromConfig(array $config): self
    {
        $mock = ProviderHttp::mockUrl($config, 'metoffice');
        return $mock === null ? new self() : new self(new ProviderHttp(null, true), $mock);
    }

    public function isMock(): bool
    {
        return $this->base !== self::BASE_URL;
    }

    public static function path(float $lat, float $lon): string
    {
        return '/point/hourly?' . http_build_query(['latitude' => round($lat, 4), 'longitude' => round($lon, 4), 'excludeParameterMetadata' => 'true']);
    }

    /** @throws \UnexpectedValueException */
    public function fetch(#[\SensitiveParameter] string $key, float $lat, float $lon, string $date, string $timezone, \DateTimeImmutable $now): array
    {
        $r = $this->http->call('GET', $this->base . self::path($lat, $lon), ['apikey' => $key, 'Accept' => 'application/json'], null, 10, 2_000_000);
        if ($r['status'] !== 200) {
            throw new \UnexpectedValueException(match ($r['status']) {
                0 => 'The Met Office could not be reached.',
                401, 403 => 'The Met Office rejected the saved API key.',
                429 => 'The Met Office daily call limit has been reached.',
                default => 'The Met Office answered with HTTP ' . $r['status'] . '.',
            });
        }
        $json = json_decode($r['body'], true);
        return self::summarise(is_array($json) ? $json : [], $date, $timezone, $now);
    }

    /** @throws \UnexpectedValueException */
    public static function summarise(array $json, string $date, string $timezone, \DateTimeImmutable $now): array
    {
        $props = $json['features'][0]['properties'] ?? null;
        $series = is_array($props) ? ($props['timeSeries'] ?? null) : null;
        $run = is_array($props) ? self::time($props['modelRunDate'] ?? null) : null;
        if (!is_array($series) || $run === null) {
            throw new \UnexpectedValueException('The Met Office forecast could not be read.');
        }
        if ($now->getTimestamp() - $run->getTimestamp() > 18 * 3600) {
            throw new \UnexpectedValueException('The Met Office forecast is out of date.');
        }
        $zone = new \DateTimeZone($timezone);
        $hours = [];
        foreach ($series as $point) {
            $at = is_array($point) ? self::time($point['time'] ?? null) : null;
            if ($at === null || !is_numeric($point['screenTemperature'] ?? null)) {
                continue;
            }
            $local = $at->setTimezone($zone);
            $hour = (int) $local->format('G');
            if ($local->format('Y-m-d') !== $date || $hour < 6 || $hour > 21) {
                continue;
            }
            $hours[$hour] = $point;
        }
        ksort($hours);
        if (count($hours) < 3) {
            throw new \UnexpectedValueException('The Met Office forecast does not cover this edition\'s date.');
        }
        $temps = array_map(static fn (array $p): float => (float) $p['screenTemperature'], $hours);
        $max = static function (string $field) use ($hours): ?float {
            $values = array_filter(array_column($hours, $field), 'is_numeric');
            return $values === [] ? null : (float) max($values);
        };
        $parts = [];
        foreach (['morning' => [6, 11], 'afternoon' => [12, 17], 'evening' => [18, 21]] as $name => [$from, $to]) {
            $slice = array_filter($hours, static fn (int $h): bool => $h >= $from && $h <= $to, ARRAY_FILTER_USE_KEY);
            $codes = [];
            foreach ($slice as $p) {
                $code = $p['significantWeatherCode'] ?? null;
                if (is_numeric($code) && isset(self::CODES[(int) $code])) {
                    $label = self::CODES[(int) $code];
                    $codes[$label] = ($codes[$label] ?? 0) + 1;
                }
            }
            if ($codes === []) {
                continue;
            }
            arsort($codes);
            $parts[$name] = (string) array_key_first($codes);
        }
        $rain = $max('probOfPrecipitation');
        $wind = $max('windSpeed10m');
        $gust = $max('windGustSpeed10m');
        return [
            'date' => $date,
            'model_run' => $run->format('Y-m-d H:i'),
            'retrieved' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'),
            'from_hour' => (int) array_key_first($hours),
            'to_hour' => (int) array_key_last($hours),
            'high_c' => (int) round(max($temps)),
            'low_c' => (int) round(min($temps)),
            'rain_pct' => $rain === null ? null : (int) round($rain),
            'wind_mph' => $wind === null ? null : (int) round($wind * 2.23694),
            'gust_mph' => $gust === null ? null : (int) round($gust * 2.23694),
            'parts' => $parts,
            'attribution' => self::ATTRIBUTION,
            'source_url' => self::SOURCE_URL,
        ];
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?Z$/', $value) !== 1) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /** Builds a sourced research packet the script writer can cite. */
    public static function packet(array $f, string $place): array
    {
        $deg = static fn (int $c): string => ($c < 0 ? 'minus ' . abs($c) : (string) $c) . ' degrees Celsius';
        $clock = static fn (int $h): string => ($h % 12 ?: 12) . ($h < 12 ? 'am' : 'pm');
        $window = 'between ' . $clock($f['from_hour']) . ' and ' . $clock($f['to_hour']);
        $facts = ["The Met Office forecasts a high of {$deg($f['high_c'])} and a low of {$deg($f['low_c'])} in {$place} {$window}."];
        if ($f['parts'] !== []) {
            $bits = [];
            foreach ($f['parts'] as $part => $label) {
                $bits[] = "{$label} in the {$part}";
            }
            $facts[] = "The Met Office outlook for {$place} is " . implode(', then ', $bits) . '.';
        }
        if ($f['rain_pct'] !== null) {
            $facts[] = "The highest chance of rain or snow in {$place} {$window} is {$f['rain_pct']} percent.";
        }
        if ($f['wind_mph'] !== null) {
            $facts[] = "Winds in {$place} reach about {$f['wind_mph']} miles per hour" . ($f['gust_mph'] !== null && $f['gust_mph'] > $f['wind_mph'] ? ", with gusts up to {$f['gust_mph']} miles per hour" : '') . '.';
        }
        $claims = [];
        foreach ($facts as $i => $fact) {
            $claims[] = [
                'claim_id' => 'weather-c' . ($i + 1), 'assertion' => $fact, 'classification' => 'forecast', 'status' => 'supported',
                'source_ids' => ['weather-1'], 'conflicting_source_ids' => [], 'corroboration' => 'Met Office forecast',
                'qualification' => '', 'as_of' => $f['retrieved'], 'publishers' => ['Met Office'],
            ];
        }
        return [
            'schema' => 'weather-v1', 'story_id' => null, 'key' => 'weather', 'headline' => 'Weather in ' . $place,
            'synopsis' => $facts[0], 'relevance' => '', 'classification' => 'weather',
            'sources' => [[
                'source_id' => 'weather-1', 'article_id' => null, 'canonical_url' => self::SOURCE_URL, 'publisher' => 'Met Office',
                'headline' => 'Global Spot forecast for ' . $place, 'published_at' => $f['model_run'], 'retrieved_at' => $f['retrieved'],
                'source_type' => 'weather_forecast', 'independent_group' => 'metoffice',
            ]],
            'claims' => $claims, 'unknowns' => [], 'live' => true, 'weather' => $f + ['place' => $place],
        ];
    }
}
