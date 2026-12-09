<?php

namespace App\Http\Controllers\Api\Farmer;

use App\Http\Controllers\Controller;
use App\Models\Farm;
use App\Services\WeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class WeatherController extends Controller
{
    public function current(
        Request $request,
        WeatherService $weatherService
    ): JsonResponse {
        return $this->weatherSection($request, $weatherService, 'current');
    }

    public function hourly(
        Request $request,
        WeatherService $weatherService
    ): JsonResponse {
        return $this->weatherSection($request, $weatherService, 'hourly');
    }

    public function daily(
        Request $request,
        WeatherService $weatherService
    ): JsonResponse {
        return $this->weatherSection($request, $weatherService, 'daily');
    }

    public function forecast(
        Request $request,
        WeatherService $weatherService
    ): JsonResponse {
        return $this->weatherSection($request, $weatherService);
    }

    public function location(Request $request): JsonResponse
    {
        $farm = Farm::where('user_id', $request->user()->id)->first();
        $hasFarmCoordinates = $farm?->latitude !== null && $farm?->longitude !== null;

        return response()->json([
            'success' => true,
            'data' => [
                'location' => [
                    'name' => $hasFarmCoordinates
                        ? ($farm->location ?: $farm->farm_name)
                        : 'Phnom Penh',
                    'latitude' => $hasFarmCoordinates ? (float) $farm->latitude : 11.56245,
                    'longitude' => $hasFarmCoordinates ? (float) $farm->longitude : 104.91601,
                    'timezone' => 'Asia/Phnom_Penh',
                    'country' => 'Cambodia',
                ],
                'default' => [
                    'name' => 'Phnom Penh',
                    'place_id' => 'phnom-penh',
                    'latitude' => 11.56245,
                    'longitude' => 104.91601,
                    'timezone' => 'Asia/Phnom_Penh',
                ],
                'supported_provinces' => [
                    'Phnom Penh',
                    'Kandal',
                    'Kampong Cham',
                    'Battambang',
                    'Siem Reap',
                    'Takeo',
                    'Prey Veng',
                ],
            ],
        ]);
    }

    public function index(
        Request $request,
        WeatherService $weatherService
    ): JsonResponse {
        try {
            $data = $weatherService->getFarmWeather(
                $request->user()->id
            );

            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $this->exceptionStatus($e, 422));
        }
    }

    private function weatherSection(
        Request $request,
        WeatherService $weatherService,
        ?string $section = null
    ): JsonResponse {
        $location = $request->validate([
            'latitude' => [
                'nullable',
                'required_with:longitude',
                'numeric',
                'between:-90,90',
            ],
            'longitude' => [
                'nullable',
                'required_with:latitude',
                'numeric',
                'between:-180,180',
            ],
            'place_id' => [
                'nullable',
                'string',
                'max:128',
                'regex:/^[A-Za-z0-9._-]+$/',
                'prohibits:latitude,longitude',
            ],
            'name' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $weather = $weatherService->getWeatherForLocation(
                isset($location['latitude']) ? (float) $location['latitude'] : null,
                isset($location['longitude']) ? (float) $location['longitude'] : null,
                $location['place_id'] ?? null,
                $location['name'] ?? null
            );

            if ($section !== null) {
                $weather = array_intersect_key($weather, array_flip([
                    'location',
                    $section,
                    'recommendations',
                    'fetched_at',
                    'is_cached',
                    'is_stale',
                    'units',
                ]));
            }

            return response()->json([
                'success' => true,
                'data' => $weather,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], $this->exceptionStatus($exception, 502));
        }
    }

    private function exceptionStatus(Throwable $exception, int $default): int
    {
        $status = $exception->getCode();

        return $status >= 400 && $status <= 599 ? $status : $default;
    }
}
