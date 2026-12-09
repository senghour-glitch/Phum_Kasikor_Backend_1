<?php

namespace App\Services;

use App\Models\Farm;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class WeatherService
{
    private const DEFAULT_PLACE_ID = 'phnom-penh';

    private const DEFAULT_LATITUDE = 11.56245;

    private const DEFAULT_LONGITUDE = 104.91601;

    /**
     * Get weather for the authenticated farmer's farm.
     */
    public function getFarmWeather(int $userId): array
    {
        $farm = Farm::where('user_id', $userId)->first();

        if (! $farm) {
            throw new RuntimeException(
                'You do not have a farm yet.'
            );
        }

        if (
            $farm->latitude === null ||
            $farm->longitude === null
        ) {
            throw new RuntimeException(
                'Farm location is required for weather information.'
            );
        }

        $weather = $this->getForecast(
            (float) $farm->latitude,
            (float) $farm->longitude
        );

        return [
            'farm' => [
                'id' => $farm->id,
                'name' => $farm->farm_name,
                'latitude' => (float) $farm->latitude,
                'longitude' => (float) $farm->longitude,
            ],
            'weather' => $weather,
        ];
    }

    /**
     * Get real weather data from Meteosource for the saved farm location.
     *
     * This is also used by:
     * Weather -> Crop -> Watering -> Harvest
     */
    public function getFarmWeatherForAi(int $userId): array
    {
        return $this->getFarmWeather($userId);
    }

    public function getForecast(
        float $latitude,
        float $longitude
    ): array {
        return $this->getWeatherForLocation($latitude, $longitude);
    }

    /**
     * Retrieve normalized weather for a Meteosource place ID or coordinates.
     *
     * @return array<string, mixed>
     */
    public function getWeatherForLocation(
        ?float $latitude = null,
        ?float $longitude = null,
        ?string $placeId = null,
        ?string $locationName = null,
    ): array {
        if (($latitude === null) !== ($longitude === null)) {
            throw new RuntimeException('Latitude and longitude must be provided together.', 422);
        }

        if ($latitude === null && $placeId === null) {
            $placeId = self::DEFAULT_PLACE_ID;
        }

        $parameters = [
            'sections' => 'current,hourly,daily',
            'timezone' => 'Asia/Phnom_Penh',
            'language' => 'en',
            'units' => 'metric',
        ];

        if ($placeId !== null) {
            $parameters['place_id'] = $placeId;
            if ($placeId === self::DEFAULT_PLACE_ID) {
                $latitude = self::DEFAULT_LATITUDE;
                $longitude = self::DEFAULT_LONGITUDE;
            }
        } else {
            $parameters['lat'] = (string) $latitude;
            $parameters['lon'] = (string) $longitude;
        }

        $placeName = $locationName
            ?? ($placeId === self::DEFAULT_PLACE_ID ? 'Phnom Penh' : 'Selected location');
        $cacheKey = 'meteosource:weather:'.hash(
            'sha256',
            json_encode([$parameters, config('services.meteosource.endpoint')])
        );
        $staleCacheKey = $cacheKey.':stale';
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $this->normalizeResponse(
                $cached['payload'],
                $latitude,
                $longitude,
                $placeId,
                $placeName,
                $cached['fetched_at'],
                false,
                true
            );
        }

        $apiKey = config('services.meteosource.api_key');

        if (! is_string($apiKey) || trim($apiKey) === '') {
            return $this->useStaleWeatherOrFail(
                $staleCacheKey,
                $latitude,
                $longitude,
                $placeId,
                $placeName,
                'Weather service is not configured. Set METEOSOURCE_API_KEY on the Laravel server.',
                503
            );
        }

        $baseUrl = rtrim((string) config('services.meteosource.base_url'), '/');
        $endpoint = '/'.ltrim((string) config('services.meteosource.endpoint'), '/');

        try {
            $response = Http::acceptJson()
                ->connectTimeout(5)
                ->timeout(12)
                ->get($baseUrl.$endpoint, [...$parameters, 'key' => $apiKey]);
        } catch (ConnectionException) {
            return $this->useStaleWeatherOrFail(
                $staleCacheKey,
                $latitude,
                $longitude,
                $placeId,
                $placeName,
                'The weather provider is temporarily unreachable. Please retry.',
                504
            );
        }

        if (! $response->successful()) {
            [$message, $status] = match ($response->status()) {
                400, 422 => ['The selected location is not available from the weather provider.', 422],
                402 => ['The weather service daily request limit has been reached.', 503],
                403 => ['Weather service credentials are invalid or the subscription is unavailable.', 503],
                429 => ['The weather service is busy. Please retry shortly.', 503],
                default => ['The weather provider could not return weather data. Please retry.', 502],
            };

            return $this->useStaleWeatherOrFail(
                $staleCacheKey,
                $latitude,
                $longitude,
                $placeId,
                $placeName,
                $message,
                $status
            );
        }

        $payload = $response->json();
        $current = is_array($payload) ? ($payload['current'] ?? null) : null;

        if (! is_array($current) || ! is_numeric($current['temperature'] ?? null)) {
            return $this->useStaleWeatherOrFail(
                $staleCacheKey,
                $latitude,
                $longitude,
                $placeId,
                $placeName,
                'The weather provider returned an incomplete response. Please retry.',
                502
            );
        }

        $fetchedAt = now('Asia/Phnom_Penh')->toIso8601String();
        $cacheValue = ['payload' => $payload, 'fetched_at' => $fetchedAt];
        Cache::put($cacheKey, $cacheValue, now()->addMinutes(10));
        Cache::put($staleCacheKey, $cacheValue, now()->addHours(24));

        return $this->normalizeResponse(
            $payload,
            $latitude,
            $longitude,
            $placeId,
            $placeName,
            $fetchedAt,
            false,
            false
        );
    }

    /**
     * Use a labeled cached response if the provider cannot be reached.
     *
     * @return array<string, mixed>
     */
    private function useStaleWeatherOrFail(
        string $cacheKey,
        ?float $latitude,
        ?float $longitude,
        ?string $placeId,
        string $placeName,
        string $message,
        int $status,
    ): array {
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $this->normalizeResponse(
                $cached['payload'],
                $latitude,
                $longitude,
                $placeId,
                $placeName,
                $cached['fetched_at'],
                true,
                true
            );
        }

        throw new RuntimeException($message, $status);
    }

    /**
     * Convert Meteosource's optional nested values into the app weather model.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeResponse(
        array $payload,
        ?float $latitude,
        ?float $longitude,
        ?string $placeId,
        string $placeName,
        string $fetchedAt,
        bool $isStale,
        bool $isCached,
    ): array {
        $current = $payload['current'] ?? [];
        $hourlyItems = $this->sectionItems($payload['hourly'] ?? []);
        $dailyItems = $this->sectionItems($payload['daily'] ?? []);
        $firstHour = $hourlyItems[0] ?? [];
        $wind = $current['wind'] ?? [];
        $currentRainfall = $this->precipitation($current['precipitation'] ?? null);
        $nextHourProbability = $this->number(
            data_get($firstHour, 'probability.precipitation')
                ?? $firstHour['precipitation_probability'] ?? null
        );
        $timezone = $payload['timezone'] ?? 'Asia/Phnom_Penh';
        $currentDescription = $this->description($current);
        $currentIcon = $current['icon_num'] ?? $current['icon'] ?? null;
        $currentTemperature = $this->number($current['temperature'] ?? null);
        $currentWindSpeed = $this->windSpeed($wind['speed'] ?? null);
        $currentTime = $current['date']
            ?? $current['time']
            ?? $firstHour['date']
            ?? $fetchedAt;

        $hourly = [
            'time' => [],
            'temperature_2m' => [],
            'weather_code' => [],
            'weather_description' => [],
            'precipitation_probability' => [],
            'precipitation' => [],
            'rain' => [],
            'wind_speed_10m' => [],
            'wind_direction_10m' => [],
            'uv_index' => [],
            'relative_humidity_2m' => [],
            'visibility' => [],
        ];

        foreach ($hourlyItems as $item) {
            $hourly['time'][] = $item['date'] ?? $item['time'] ?? '';
            $hourly['temperature_2m'][] = $this->number($item['temperature'] ?? null);
            $hourly['weather_code'][] = $this->weatherCode($this->description($item));
            $hourly['weather_description'][] = $this->description($item);
            $hourly['precipitation_probability'][] = $this->number(
                data_get($item, 'probability.precipitation')
                    ?? $item['precipitation_probability'] ?? null
            );
            $precipitation = $this->precipitation($item['precipitation'] ?? null);
            $hourly['precipitation'][] = $precipitation;
            $hourly['rain'][] = $precipitation;
            $hourly['wind_speed_10m'][] = $this->windSpeed(data_get($item, 'wind.speed'));
            $hourly['wind_direction_10m'][] = $this->directionAngle(
                data_get($item, 'wind.angle') ?? data_get($item, 'wind.dir')
            );
            $hourly['uv_index'][] = $this->number($item['uv_index'] ?? null);
            $hourly['relative_humidity_2m'][] = $this->number($item['humidity'] ?? null);
            $hourly['visibility'][] = $this->number($item['visibility'] ?? null);
        }

        $daily = [
            'time' => [],
            'weather_code' => [],
            'weather_description' => [],
            'temperature_2m_max' => [],
            'temperature_2m_min' => [],
            'precipitation_sum' => [],
            'rain_sum' => [],
            'precipitation_probability_max' => [],
            'wind_speed_10m_max' => [],
            'wind_direction_10m_dominant' => [],
            'uv_index_max' => [],
            'sunrise' => [],
            'sunset' => [],
            'visibility_max' => [],
        ];

        foreach ($dailyItems as $item) {
            $allDay = $item['all_day'] ?? [];
            $dailyWind = $item['wind'] ?? $allDay['wind'] ?? [];
            $dailyDescription = $this->description($item);
            $daily['time'][] = $item['day'] ?? $item['date'] ?? '';
            $daily['weather_code'][] = $this->weatherCode($dailyDescription);
            $daily['weather_description'][] = $dailyDescription;
            $daily['temperature_2m_max'][] = $this->number($allDay['temperature_max'] ?? null);
            $daily['temperature_2m_min'][] = $this->number($allDay['temperature_min'] ?? null);
            $precipitation = $this->precipitation($allDay['precipitation'] ?? $item['precipitation'] ?? null);
            $daily['precipitation_sum'][] = $precipitation;
            $daily['rain_sum'][] = $precipitation;
            $daily['precipitation_probability_max'][] = $this->number(
                data_get($allDay, 'probability.precipitation')
                    ?? data_get($item, 'probability.precipitation')
            );
            $daily['wind_speed_10m_max'][] = $this->windSpeed($dailyWind['speed'] ?? $allDay['wind_speed'] ?? null);
            $daily['wind_direction_10m_dominant'][] = $this->directionAngle(
                $dailyWind['angle'] ?? $dailyWind['dir'] ?? null
            );
            $daily['uv_index_max'][] = $this->number($item['uv_index'] ?? null);
            $daily['sunrise'][] = data_get($item, 'astro.sun.rise', '');
            $daily['sunset'][] = data_get($item, 'astro.sun.set', '');
            $daily['visibility_max'][] = $this->number($item['visibility'] ?? null);
        }

        $humidity = $this->number($current['humidity'] ?? null);
        $uvIndex = $this->number($current['uv_index'] ?? null);
        $pressure = $this->number($current['pressure'] ?? null);
        $cloudCover = $this->number($current['cloud_cover'] ?? null);
        $current = [
            'time' => $currentTime,
            'temperature_2m' => $currentTemperature,
            'apparent_temperature' => $this->number($current['feels_like'] ?? null),
            'weather_code' => $this->weatherCode($currentDescription),
            'weather_description' => $currentDescription,
            'relative_humidity_2m' => $humidity,
            'wind_speed_10m' => $currentWindSpeed,
            'wind_direction_10m' => $this->directionAngle($wind['angle'] ?? $wind['dir'] ?? null),
            'wind_direction_text' => $wind['dir'] ?? null,
            'pressure_msl' => $pressure,
            'surface_pressure' => $pressure,
            'visibility' => $this->visibility($current['visibility'] ?? null),
            'uv_index' => $uvIndex,
            'precipitation' => $currentRainfall,
            'rain' => $currentRainfall,
            'rain_probability' => $nextHourProbability,
            'cloud_cover' => $cloudCover,
            'is_day' => $this->isDaytime($currentTime, $dailyItems, $current),
            'icon_num' => $currentIcon,
        ];

        $location = [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'name' => $placeName,
            'place_id' => $placeId,
            'country' => 'Cambodia',
            'country_code' => 'KH',
            'timezone' => $timezone,
        ];
        $recommendations = $this->recommendations(
            $current,
            $hourly,
            $daily,
            $humidity,
            $uvIndex,
            $currentWindSpeed
        );
        $rainProbability = $nextHourProbability
            ?? ($daily['precipitation_probability_max'][0] ?? null);

        return [
            'location' => $location,
            'current' => $current,
            'hourly' => $hourly,
            'daily' => $daily,
            'recommendations' => $recommendations,
            'temperature' => $currentTemperature,
            'rainfall_mm' => $currentRainfall,
            'rain_probability' => $rainProbability,
            'fetched_at' => $fetchedAt,
            'is_cached' => $isCached,
            'is_stale' => $isStale,
            'units' => 'metric',
        ];
    }

    /**
     * @param  array<string, mixed>  $section
     * @return list<array<string, mixed>>
     */
    private function sectionItems(array $section): array
    {
        $items = $section['data'] ?? null;

        if (is_array($items) && array_is_list($items)) {
            return array_values(array_filter($items, 'is_array'));
        }

        return $section === [] ? [] : [$section];
    }

    /**
     * @param  array<string, mixed>  $weather
     */
    private function description(array $weather): string
    {
        return (string) ($weather['summary'] ?? $weather['weather'] ?? '');
    }

    private function precipitation(mixed $precipitation): ?float
    {
        if (is_array($precipitation)) {
            return $this->number($precipitation['total'] ?? null);
        }

        return $this->number($precipitation);
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function windSpeed(mixed $metersPerSecond): ?float
    {
        $speed = $this->number($metersPerSecond);

        return $speed === null ? null : round($speed * 3.6, 1);
    }

    private function visibility(mixed $kilometers): ?float
    {
        $visibility = $this->number($kilometers);

        return $visibility === null ? null : $visibility * 1000;
    }

    /**
     * Prefer the provider's sunrise/sunset times because icon_num is numeric
     * and does not indicate whether the observation is daytime or nighttime.
     *
     * @param  list<array<string, mixed>>  $dailyItems
     * @param  array<string, mixed>  $current
     */
    private function isDaytime(
        string $observationTime,
        array $dailyItems,
        array $current,
    ): bool {
        $icon = $current['icon'] ?? null;
        if (is_string($icon) && str_contains(strtolower($icon), 'night')) {
            return false;
        }

        $sunrise = data_get($dailyItems[0] ?? [], 'astro.sun.rise');
        $sunset = data_get($dailyItems[0] ?? [], 'astro.sun.set');
        $observation = date_parse($observationTime);
        $rise = is_string($sunrise) ? date_parse($sunrise) : false;
        $set = is_string($sunset) ? date_parse($sunset) : false;

        if (
            $observation['error_count'] === 0
            && is_array($rise)
            && is_array($set)
            && $rise['error_count'] === 0
            && $set['error_count'] === 0
            && is_int($observation['hour'])
            && is_int($observation['minute'])
            && is_int($rise['hour'])
            && is_int($rise['minute'])
            && is_int($set['hour'])
            && is_int($set['minute'])
        ) {
            $observationMinutes = $observation['hour'] * 60 + $observation['minute'];
            $sunriseMinutes = $rise['hour'] * 60 + $rise['minute'];
            $sunsetMinutes = $set['hour'] * 60 + $set['minute'];

            return $observationMinutes >= $sunriseMinutes
                && $observationMinutes < $sunsetMinutes;
        }

        return true;
    }

    private function directionAngle(mixed $direction): ?int
    {
        if (is_numeric($direction)) {
            return (int) round((float) $direction) % 360;
        }

        if (! is_string($direction)) {
            return null;
        }

        $directions = [
            'N' => 0, 'NNE' => 23, 'NE' => 45, 'ENE' => 68,
            'E' => 90, 'ESE' => 113, 'SE' => 135, 'SSE' => 158,
            'S' => 180, 'SSW' => 203, 'SW' => 225, 'WSW' => 248,
            'W' => 270, 'WNW' => 293, 'NW' => 315, 'NNW' => 338,
        ];

        return $directions[strtoupper($direction)] ?? null;
    }

    private function weatherCode(string $description): int
    {
        $description = strtolower($description);

        return match (true) {
            str_contains($description, 'thunder') || str_contains($description, 'storm') => 95,
            str_contains($description, 'snow') => 71,
            str_contains($description, 'rain') || str_contains($description, 'shower') => 61,
            str_contains($description, 'drizzle') => 51,
            str_contains($description, 'fog') || str_contains($description, 'mist') => 45,
            str_contains($description, 'overcast') => 3,
            str_contains($description, 'cloud') => 2,
            str_contains($description, 'clear') || str_contains($description, 'sun') => 0,
            default => 1,
        };
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $hourly
     * @param  array<string, mixed>  $daily
     * @return list<array{title: string, message: string, basis: string}>
     */
    private function recommendations(
        array $current,
        array $hourly,
        array $daily,
        ?float $humidity,
        ?float $uvIndex,
        ?float $windSpeed,
    ): array {
        $recommendations = [];
        $rainProbabilities = array_filter(
            array_slice($hourly['precipitation_probability'], 0, 24),
            static fn (?float $value): bool => $value !== null
        );
        $forecastRainProbability = $rainProbabilities === []
            ? ($daily['precipitation_probability_max'][0] ?? null)
            : max($rainProbabilities);

        if ($forecastRainProbability !== null && $forecastRainProbability >= 60) {
            $recommendations[] = [
                'title' => 'Rain in the forecast',
                'message' => 'The forecast indicates a higher chance of rain. Check field drainage and cover harvested crops if rain occurs.',
                'basis' => 'forecast',
            ];
        }

        if (($current['temperature_2m'] ?? null) !== null && $current['temperature_2m'] >= 35) {
            $recommendations[] = [
                'title' => 'High temperature',
                'message' => 'Current temperatures are high. Check soil moisture, consider appropriate irrigation, and provide shade for sensitive crops.',
                'basis' => 'current observation',
            ];
        }

        if ($windSpeed !== null && $windSpeed >= 36) {
            $recommendations[] = [
                'title' => 'Strong winds',
                'message' => 'Current winds are strong. Secure greenhouse coverings and protect tall or vulnerable crops.',
                'basis' => 'current observation',
            ];
        }

        if ($humidity !== null && $humidity >= 80) {
            $recommendations[] = [
                'title' => 'High humidity',
                'message' => 'Current humidity is high. Monitor crops for signs of fungal disease and allow adequate airflow where practical.',
                'basis' => 'current observation',
            ];
        }

        if ($uvIndex !== null && $uvIndex >= 8) {
            $recommendations[] = [
                'title' => 'Very high UV',
                'message' => 'The current UV index is very high. Plan outdoor work for safer hours and consider protection for exposed crops.',
                'basis' => 'current observation',
            ];
        }

        if ($recommendations === []) {
            $hasObservationAndForecastData = $humidity !== null
                && $uvIndex !== null
                && $windSpeed !== null
                && $forecastRainProbability !== null;

            $recommendations[] = $hasObservationAndForecastData
                ? [
                    'title' => 'Potentially favorable conditions',
                    'message' => 'Available observations and forecasts show no elevated heat, wind, humidity, UV, or rain alert. Conditions may be suitable for outdoor work, but this is not a guarantee.',
                    'basis' => 'current observation and forecast',
                ]
                : [
                    'title' => 'Weather data incomplete',
                    'message' => 'No advisory trigger was found in the weather fields available for this location. Some metrics may not be included in the active subscription; continue monitoring local conditions and forecasts.',
                    'basis' => 'available weather data',
                ];
        }

        return $recommendations;
    }
}
