<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Research\LiveDraftContent;
use MorningBrief\Infrastructure\Adapters\MetOfficeForecast;
use MorningBrief\Infrastructure\Clock;

/** Optional Met Office weather. Off until the owner enables it and saves a key and a location. */
final class WeatherService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly SetupService $setup,
        private readonly MetOfficeForecast $client,
        private readonly Clock $clock,
    ) {
    }

    /** @return array{place:string,latitude:float,longitude:float}|null */
    public static function location(array $settings): ?array
    {
        $place = trim((string) ($settings['place'] ?? ''));
        $lat = $settings['latitude'] ?? '';
        $lon = $settings['longitude'] ?? '';
        if ($place === '' || !is_numeric($lat) || !is_numeric($lon) || abs((float) $lat) > 85 || abs((float) $lon) > 180) {
            return null;
        }
        return ['place' => $place, 'latitude' => (float) $lat, 'longitude' => (float) $lon];
    }

    public function settings(): array
    {
        return (array) $this->settings->get('weather');
    }

    /** The location to use for a new live draft, or null when weather is off or incomplete. */
    public function active(): ?array
    {
        $settings = $this->settings();
        if (empty($settings['enabled']) || $this->setup->credential('metoffice') === null) {
            return null;
        }
        return self::location($settings);
    }

    public function save(array $input, int $userId): array
    {
        $place = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['place'] ?? '')));
        $lat = trim((string) ($input['latitude'] ?? ''));
        $lon = trim((string) ($input['longitude'] ?? ''));
        $enabled = !empty($input['enabled']);
        if ($place !== '' && (mb_strlen($place) > 80 || preg_match('/[\x00-\x1f<>]/', $place) === 1 || LiveDraftContent::hasLinkOrMarkup($place))) {
            throw new \InvalidArgumentException('Enter a place name of up to 80 characters.');
        }
        foreach (['Latitude' => [$lat, 85], 'Longitude' => [$lon, 180]] as $label => [$value, $limit]) {
            if ($value !== '' && (preg_match('/^-?\d{1,3}(\.\d{1,8})?$/', $value) !== 1 || abs((float) $value) > $limit)) {
                throw new \InvalidArgumentException($label . ' must be a decimal number between -' . $limit . ' and ' . $limit . '.');
            }
        }
        $next = ['enabled' => $enabled, 'place' => $place, 'latitude' => $lat, 'longitude' => $lon];
        if ($enabled && self::location($next) === null) {
            throw new \InvalidArgumentException('Enter a place name, latitude and longitude before turning weather on.');
        }
        if ($enabled && $this->setup->credential('metoffice') === null) {
            throw new \InvalidArgumentException('Save your Met Office API key in provider setup before turning weather on.');
        }
        $this->settings->put('weather', $next, $userId);
        return $next;
    }

    /** Fetches the forecast once. Any failure is returned as a reason to skip the segment. */
    public function forDraft(array $location, string $date, string $timezone): array
    {
        $base = ['provider' => 'metoffice', 'product' => MetOfficeForecast::PRODUCT, 'plan' => 'free', 'cost_micros' => 0, 'attribution' => MetOfficeForecast::ATTRIBUTION];
        try {
            $key = $this->setup->credential('metoffice');
            if ($key === null) {
                throw new \UnexpectedValueException('The Met Office API key is missing.');
            }
            $forecast = $this->client->fetch($key, (float) $location['latitude'], (float) $location['longitude'], $date, $timezone, $this->clock->nowUtc());
            return $base + ['status' => 'ok', 'packet' => MetOfficeForecast::packet($forecast, (string) $location['place'])];
        } catch (\UnexpectedValueException $e) {
            return $base + ['status' => 'skipped', 'reason' => $e->getMessage()];
        } catch (\Throwable) {
            return $base + ['status' => 'skipped', 'reason' => 'The Met Office forecast could not be fetched.'];
        }
    }
}
