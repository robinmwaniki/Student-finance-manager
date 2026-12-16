<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class SkylineWeatherService
{
    public function geocode(string $query): ?array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? $query);
        if ($query === '' || mb_strlen($query) > 120) {
            return null;
        }

        return Cache::remember('skyline:geocode:'.hash('sha256', mb_strtolower($query)), now()->addDays(7), function () use ($query): ?array {
            try {
                $response = Http::acceptJson()->timeout(5)->connectTimeout(3)->get('https://geocoding-api.open-meteo.com/v1/search', [
                    'name' => $query, 'count' => 1, 'language' => 'en', 'format' => 'json',
                ]);
                $response->throw();

                $place = $response->json('results.0');
                if (is_array($place) === false || is_numeric($place['latitude'] ?? null) === false || is_numeric($place['longitude'] ?? null) === false) {
                    return null;
                }

                return [
                    'latitude' => (float) $place['latitude'],
                    'longitude' => (float) $place['longitude'],
                    'label' => trim(implode(', ', array_filter([
                        $place['name'] ?? null, $place['admin1'] ?? null, $place['country'] ?? null,
                    ], 'is_string'))),
                ];
            } catch (Throwable) {
                return null;
            }
        });
    }

    public function forecast(float $latitude, float $longitude): array
    {
        abort_if($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180, 422);

        $key = 'skyline:forecast:'.round($latitude, 2).':'.round($longitude, 2);

        return $this->cached($key, 15, function () use ($latitude, $longitude): array {
            $response = Http::acceptJson()->timeout(7)->connectTimeout(3)->get('https://api.open-meteo.com/v1/forecast', [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'current' => 'temperature_2m,relative_humidity_2m,apparent_temperature,is_day,weather_code,cloud_cover,pressure_msl,wind_speed_10m,wind_direction_10m,wind_gusts_10m',
                'hourly' => 'temperature_2m,precipitation_probability,precipitation,uv_index,weather_code',
                'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,sunrise,sunset,precipitation_probability_max,uv_index_max',
                'temperature_unit' => 'celsius', 'wind_speed_unit' => 'kmh', 'timezone' => 'auto', 'forecast_days' => 5,
            ]);
            $response->throw();

            $payload = $response->json();
            $current = $payload['current'] ?? null;
            $hourly = $payload['hourly'] ?? null;
            $daily = $payload['daily'] ?? null;
            if (is_array($current) === false || is_numeric($current['temperature_2m'] ?? null) === false
                || is_array($hourly) === false || is_array($hourly['time'] ?? null) === false
                || is_array($daily) === false || is_array($daily['time'] ?? null) === false) {
                throw new \RuntimeException('The weather provider returned incomplete forecast data.');
            }

            $hours = [];
            foreach (array_slice($hourly['time'], 0, 24, true) as $index => $time) {
                if (is_string($time) === false) {
                    continue;
                }
                $hours[] = [
                    'time' => $time,
                    'temperature' => $this->numberAt($hourly, 'temperature_2m', $index),
                    'precipitation_probability' => $this->numberAt($hourly, 'precipitation_probability', $index),
                    'precipitation_mm' => $this->numberAt($hourly, 'precipitation', $index),
                    'uv_index' => $this->numberAt($hourly, 'uv_index', $index),
                    'weather_code' => $this->numberAt($hourly, 'weather_code', $index),
                ];
            }
            $days = [];
            foreach (array_slice($daily['time'], 0, 5, true) as $index => $date) {
                if (is_string($date) === false) {
                    continue;
                }
                $days[] = [
                    'date' => $date,
                    'weather_code' => $this->numberAt($daily, 'weather_code', $index),
                    'temperature_max' => $this->numberAt($daily, 'temperature_2m_max', $index),
                    'temperature_min' => $this->numberAt($daily, 'temperature_2m_min', $index),
                    'precipitation_probability_max' => $this->numberAt($daily, 'precipitation_probability_max', $index),
                    'uv_index_max' => $this->numberAt($daily, 'uv_index_max', $index),
                    'sunrise' => $daily['sunrise'][$index] ?? null,
                    'sunset' => $daily['sunset'][$index] ?? null,
                ];
            }

            return [
                'available' => true, 'current' => $current, 'hourly' => $hours, 'daily' => $days,
                'timezone' => $payload['timezone'] ?? null, 'source' => 'Open-Meteo',
                'fetched_at' => now('UTC')->toIso8601String(),
                'delay_note' => 'Forecast values are model-based and may differ from local observations.',
            ];
        });
    }

    public function airQuality(float $latitude, float $longitude): array
    {
        $key = 'skyline:air-quality:'.round($latitude, 2).':'.round($longitude, 2);

        return $this->cached($key, 60, function () use ($latitude, $longitude): array {
            $response = Http::acceptJson()->timeout(6)->connectTimeout(3)->get('https://air-quality-api.open-meteo.com/v1/air-quality', [
                'latitude' => $latitude, 'longitude' => $longitude,
                'hourly' => 'us_aqi,pm2_5,pm10', 'forecast_hours' => 24, 'timezone' => 'auto',
            ]);
            $response->throw();

            $hourly = $response->json('hourly');
            if (is_array($hourly) === false || is_array($hourly['time'] ?? null) === false || $hourly['time'] === []) {
                throw new \RuntimeException('The air-quality provider returned incomplete data.');
            }
            $index = 0;
            $now = time();
            foreach ($hourly['time'] as $i => $time) {
                $candidate = is_string($time) ? strtotime($time) : false;
                if ($candidate !== false && abs($candidate - $now) < abs((strtotime($hourly['time'][$index]) ?: $now) - $now)) {
                    $index = $i;
                }
            }
            $aqi = $this->numberAt($hourly, 'us_aqi', $index);
            $category = match (true) {
                $aqi === null => 'Unavailable',
                $aqi <= 50 => 'Good',
                $aqi <= 100 => 'Moderate',
                $aqi <= 150 => 'Unhealthy for sensitive groups',
                $aqi <= 200 => 'Unhealthy',
                $aqi <= 300 => 'Very unhealthy',
                default => 'Hazardous',
            };

            return [
                'available' => $aqi !== null, 'us_aqi' => $aqi,
                'pm2_5' => $this->numberAt($hourly, 'pm2_5', $index),
                'pm10' => $this->numberAt($hourly, 'pm10', $index),
                'category' => $category, 'modelled' => true,
                'time' => $hourly['time'][$index] ?? null,
                'source' => 'Open-Meteo Air Quality API',
            ];
        });
    }

    private function numberAt(array $data, string $key, int $index): ?float
    {
        $value = $data[$key][$index] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    private function cached(string $key, int $minutes, callable $fetch): array
    {
        try {
            return Cache::remember($key, now()->addMinutes($minutes), $fetch);
        } catch (Throwable) {
            return ['available' => false, 'message' => 'Weather information is temporarily unavailable. Please try again later.'];
        }
    }
}
