<?php

declare(strict_types=1);

/** A Met Office Global Spot hourly response covering the given UTC day and the next. */
function fake_metoffice_hourly(DateTimeImmutable $now): array
{
    $start = $now->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
    $series = [];
    for ($h = 0; $h < 48; $h++) {
        $hour = $h % 24;
        $series[] = [
            'time' => $start->modify("+{$h} hours")->format('Y-m-d\TH:i\Z'),
            'screenTemperature' => round(4 + 5 * sin(M_PI * ($hour - 6) / 18), 1),
            'windSpeed10m' => 4.5 + ($hour % 3),
            'windGustSpeed10m' => 9.0 + ($hour % 4),
            'significantWeatherCode' => $hour < 12 ? 7 : ($hour < 18 ? 12 : 3),
            'probOfPrecipitation' => $hour >= 12 && $hour < 18 ? 60 : 15,
        ];
    }
    return ['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['modelRunDate' => $now->setTimezone(new DateTimeZone('UTC'))->modify('-1 hour')->format('Y-m-d\TH:i\Z'), 'timeSeries' => $series]]]];
}
