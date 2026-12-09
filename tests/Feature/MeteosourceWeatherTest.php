<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MeteosourceWeatherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'services.meteosource.api_key' => 'test-server-secret',
            'services.meteosource.base_url' => 'https://www.meteosource.com',
            'services.meteosource.endpoint' => '/api/v1/free/point',
        ]);
        Cache::flush();
    }

    public function test_forecast_endpoint_returns_normalized_real_provider_fields(): void
    {
        Http::fake([
            'www.meteosource.com/api/v1/free/point*' => Http::response(
                $this->providerResponse()
            ),
        ]);
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/weather/forecast?latitude=13.1&longitude=103.2&name=Battambang')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.location.name', 'Battambang')
            ->assertJsonPath('data.current.temperature_2m', 31.2)
            ->assertJsonPath('data.current.apparent_temperature', 34.8)
            ->assertJsonPath('data.current.weather_description', 'Mostly cloudy')
            ->assertJsonPath('data.current.is_day', true)
            ->assertJsonPath('data.current.cloud_cover', 67)
            ->assertJsonPath('data.current.uv_index', 8.5)
            ->assertJsonPath('data.hourly.temperature_2m.0', 31.2)
            ->assertJsonPath('data.hourly.precipitation_probability.0', 75)
            ->assertJsonPath('data.daily.temperature_2m_max.0', 32.8)
            ->assertJsonPath('data.daily.sunrise.0', '2026-12-08T06:07:12')
            ->assertJsonPath('data.recommendations.0.basis', 'forecast');

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/api/v1/free/point')
                && $request['key'] === 'test-server-secret'
                && $request['lat'] === '13.1'
                && $request['lon'] === '103.2'
                && $request['sections'] === 'current,hourly,daily'
                && $request['timezone'] === 'Asia/Phnom_Penh'
                && $request['language'] === 'en'
                && $request['units'] === 'metric';
        });
    }

    public function test_weather_sections_default_to_phnom_penh_and_share_cached_provider_data(): void
    {
        Http::fake([
            'www.meteosource.com/api/v1/free/point*' => Http::response(
                $this->providerResponse()
            ),
        ]);
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/weather/forecast')
            ->assertOk()
            ->assertJsonPath('data.location.name', 'Phnom Penh')
            ->assertJsonPath('data.location.place_id', 'phnom-penh');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/weather/current')
            ->assertOk()
            ->assertJsonPath('data.current.temperature_2m', 31.2)
            ->assertJsonPath('data.is_cached', true)
            ->assertJsonPath('data.is_stale', false)
            ->assertJsonMissingPath('data.hourly');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['place_id'] === 'phnom-penh');
    }

    public function test_current_daylight_uses_provider_sunrise_and_sunset(): void
    {
        $providerResponse = $this->providerResponse();
        $providerResponse['hourly']['data'][0]['date'] = '2026-12-08T20:00:00';
        Http::fake([
            'www.meteosource.com/api/v1/free/point*' => Http::response($providerResponse),
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/weather/current')
            ->assertOk()
            ->assertJsonPath('data.current.is_day', false);
    }

    public function test_weather_endpoints_require_authentication_and_validate_locations(): void
    {
        $this->getJson('/api/weather/forecast')->assertUnauthorized();

        Http::preventStrayRequests();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/weather/forecast?latitude=91&longitude=181')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['latitude', 'longitude']);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/weather/forecast?place_id=bad%20place')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['place_id']);
    }

    public function test_invalid_provider_credentials_are_reported_without_exposing_the_key(): void
    {
        Http::fake([
            'www.meteosource.com/api/v1/free/point*' => Http::response([
                'detail' => 'Invalid API key',
            ], 403),
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/weather/forecast')
            ->assertServiceUnavailable()
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'Weather service credentials are invalid or the subscription is unavailable.'
            )
            ->assertDontSee('test-server-secret');
    }

    public function test_stale_weather_is_labeled_when_the_provider_becomes_unavailable(): void
    {
        Http::fake([
            'www.meteosource.com/api/v1/free/point*' => Http::sequence()
                ->push($this->providerResponse())
                ->push(['detail' => 'Provider unavailable'], 503),
        ]);
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/weather/forecast')
            ->assertOk()
            ->assertJsonPath('data.is_stale', false);

        $this->travel(11)->minutes();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/weather/forecast')
            ->assertOk()
            ->assertJsonPath('data.is_cached', true)
            ->assertJsonPath('data.is_stale', true)
            ->assertJsonPath('data.current.temperature_2m', 31.2);

        Http::assertSentCount(2);
    }

    public function test_provider_timeout_returns_a_friendly_gateway_timeout(): void
    {
        Http::fake(function (): never {
            throw new ConnectionException('Provider connection failed.');
        });

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/weather/forecast')
            ->assertStatus(504)
            ->assertJsonPath(
                'message',
                'The weather provider is temporarily unreachable. Please retry.'
            );
    }

    /**
     * @return array<string, mixed>
     */
    private function providerResponse(): array
    {
        return [
            'timezone' => 'Asia/Phnom_Penh',
            'units' => 'metric',
            'current' => [
                'icon_num' => 5,
                'summary' => 'Mostly cloudy',
                'temperature' => 31.2,
                'feels_like' => 34.8,
                'wind' => ['speed' => 2, 'angle' => 135, 'dir' => 'SE'],
                'precipitation' => ['total' => 0],
                'cloud_cover' => 67,
                'pressure' => 1007,
                'uv_index' => 8.5,
                'humidity' => 85,
                'visibility' => 12,
            ],
            'hourly' => [
                'data' => [
                    [
                        'date' => '2026-12-08T16:00:00',
                        'icon' => 5,
                        'summary' => 'Mostly cloudy',
                        'temperature' => 31.2,
                        'feels_like' => 34.8,
                        'wind' => ['speed' => 2, 'angle' => 135, 'dir' => 'SE'],
                        'cloud_cover' => ['total' => 67],
                        'pressure' => 1007,
                        'precipitation' => ['total' => 0],
                        'probability' => ['precipitation' => 75],
                        'humidity' => 85,
                        'uv_index' => 8.5,
                    ],
                    [
                        'date' => '2026-12-08T17:00:00',
                        'summary' => 'Partly sunny',
                        'temperature' => 30.8,
                        'probability' => ['precipitation' => 55],
                    ],
                ],
            ],
            'daily' => [
                'data' => [
                    [
                        'day' => '2026-12-08',
                        'icon' => 4,
                        'summary' => 'Showers in the afternoon',
                        'all_day' => [
                            'temperature_min' => 26,
                            'temperature_max' => 32.8,
                            'wind_speed' => 1.5,
                            'probability' => ['precipitation' => 70],
                            'precipitation' => ['total' => 4],
                        ],
                        'astro' => [
                            'sun' => [
                                'rise' => '2026-12-08T06:07:12',
                                'set' => '2026-12-08T17:36:14',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
