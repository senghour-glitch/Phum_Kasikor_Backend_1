<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LocationControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_place_search_returns_cambodian_suggestions(): void
    {
        config(['services.google_maps.api_key' => 'test-server-key']);
        Http::fake([
            'https://places.googleapis.com/v1/places:autocomplete' => Http::response([
                'suggestions' => [
                    [
                        'placePrediction' => [
                            'placeId' => 'place-battambang',
                            'text' => ['text' => 'Battambang, Cambodia'],
                            'structuredFormat' => [
                                'mainText' => ['text' => 'Battambang'],
                                'secondaryText' => ['text' => 'Cambodia'],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/location/search', [
                'query' => 'បាត់ដំបង',
                'language' => 'km',
                'session_token' => 'location-search-session',
            ])
            ->assertOk()
            ->assertJsonPath('suggestions.0.place_id', 'place-battambang')
            ->assertJsonPath('suggestions.0.primary_text', 'Battambang')
            ->assertJsonPath('suggestions.0.secondary_text', 'Cambodia');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'places:autocomplete') &&
            $request->hasHeader('X-Goog-Api-Key', 'test-server-key') &&
            data_get($request->data(), 'input') === 'បាត់ដំបង' &&
            data_get($request->data(), 'includedRegionCodes.0') === 'KH' &&
            data_get($request->data(), 'languageCode') === 'km'
        );
    }

    public function test_place_details_returns_coordinates_for_selected_suggestion(): void
    {
        config(['services.google_maps.api_key' => 'test-server-key']);
        Http::fake([
            'https://places.googleapis.com/v1/places/place-battambang*' => Http::response([
                'id' => 'place-battambang',
                'displayName' => ['text' => 'Battambang'],
                'formattedAddress' => 'Battambang, Cambodia',
                'location' => ['latitude' => 13.0957, 'longitude' => 103.2022],
            ]),
        ]);

        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/location/place-details', [
                'place_id' => 'place-battambang',
                'session_token' => 'location-search-session',
            ])
            ->assertOk()
            ->assertJsonPath('place.latitude', 13.0957)
            ->assertJsonPath('place.longitude', 103.2022)
            ->assertJsonPath('place.formatted_address', 'Battambang, Cambodia');
    }

    public function test_place_search_requires_authentication_and_server_key(): void
    {
        $this->postJson('/api/location/search', ['query' => 'Phnom Penh'])
            ->assertUnauthorized();

        config(['services.google_maps.api_key' => null]);
        Http::preventStrayRequests();

        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/location/search', ['query' => 'Phnom Penh'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Location search is not configured. Set GOOGLE_MAPS_SERVER_API_KEY on the Laravel server.');
    }

    public function test_reverse_geocodes_phnom_penh_administrative_fields(): void
    {
        Http::fake([
            'https://nominatim.openstreetmap.org/reverse*' => Http::response([
                'display_name' => 'បឹងកេងកង, ភ្នំពេញ, កម្ពុជា',
                'address' => [
                    'state' => 'ភ្នំពេញ',
                    'city_district' => 'ខណ្ឌចំការមន',
                    'suburb' => 'សង្កាត់បឹងកេងកងទី១',
                    'country' => 'កម្ពុជា',
                ],
            ]),
        ]);

        $this->postJson('/api/location/reverse-geocode', [
            'latitude' => 11.562103,
            'longitude' => 104.890393,
        ])
            ->assertOk()
            ->assertJsonPath('location.province', 'ភ្នំពេញ')
            ->assertJsonPath('location.district', 'ខណ្ឌចំការមន')
            ->assertJsonPath('location.commune', 'សង្កាត់បឹងកេងកងទី១')
            ->assertJsonPath('location.latitude', 11.562103)
            ->assertJsonPath('location.longitude', 104.890393);

        Http::assertSent(fn (Request $request): bool => $request['accept-language'] === 'km,en'
        );
    }

    public function test_reverse_geocodes_other_cambodian_province_component_names(): void
    {
        Http::fake([
            'https://nominatim.openstreetmap.org/reverse*' => Http::response([
                'display_name' => 'Battambang, Cambodia',
                'address' => [
                    'province' => 'Battambang',
                    'county' => 'Banan District',
                    'commune' => 'Kantueu Commune',
                    'village' => 'Kantueu Village',
                    'country' => 'Cambodia',
                ],
            ]),
        ]);

        $this->postJson('/api/location/reverse-geocode', [
            'latitude' => 13.0957,
            'longitude' => 103.2022,
        ])
            ->assertOk()
            ->assertJsonPath('location.province', 'Battambang')
            ->assertJsonPath('location.district', 'Banan District')
            ->assertJsonPath('location.commune', 'Kantueu Commune')
            ->assertJsonPath('location.village', 'Kantueu Village');
    }

    public function test_reverse_geocode_handles_missing_components_without_inventing_values(): void
    {
        Http::fake([
            'https://nominatim.openstreetmap.org/reverse*' => Http::response([
                'display_name' => 'Cambodia',
                'address' => ['country' => 'Cambodia'],
            ]),
        ]);

        $this->postJson('/api/location/reverse-geocode', [
            'latitude' => 12.5,
            'longitude' => 104.5,
        ])
            ->assertOk()
            ->assertJsonPath('location.province', null)
            ->assertJsonPath('location.district', null)
            ->assertJsonPath('location.commune', null);
    }

    public function test_reverse_geocode_validates_coordinates_and_handles_provider_errors(): void
    {
        $this->postJson('/api/location/reverse-geocode', [
            'latitude' => 91,
            'longitude' => 181,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['latitude', 'longitude']);

        Http::fake([
            'https://nominatim.openstreetmap.org/reverse*' => Http::response([], 503),
        ]);

        $this->postJson('/api/location/reverse-geocode', [
            'latitude' => 12.5,
            'longitude' => 104.5,
        ])->assertStatus(502);

        Http::fake(function (): never {
            throw new ConnectionException('Provider is unreachable.');
        });

        $this->postJson('/api/location/reverse-geocode', [
            'latitude' => 12.5,
            'longitude' => 104.5,
        ])
            ->assertStatus(502)
            ->assertJsonPath('message', 'The address service is temporarily unavailable. Please retry.');
    }

    public function test_profile_location_saves_coordinates_to_farm_and_user(): void
    {
        $user = User::factory()->create(['role' => UserRole::FARMER]);
        $farm = $user->farms()->create(['farm_name' => 'Test farm']);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/profile/location', [
                'province' => 'Battambang',
                'district' => 'Banan District',
                'commune' => 'Kantueu Commune',
                'village' => 'Kantueu Village',
                'latitude' => 13.0957,
                'longitude' => 103.2022,
            ])
            ->assertOk()
            ->assertJsonPath('farm.id', $farm->id)
            ->assertJsonPath('farm.location', 'Battambang, Banan District, Kantueu Commune, Kantueu Village')
            ->assertJsonPath('farm.latitude', 13.0957)
            ->assertJsonPath('farm.longitude', 103.2022)
            ->assertJsonPath('user.latitude', 13.0957)
            ->assertJsonPath('user.longitude', 103.2022);

        $this->assertDatabaseHas('farms', [
            'id' => $farm->id,
            'location' => 'Battambang, Banan District, Kantueu Commune, Kantueu Village',
            'latitude' => 13.0957,
            'longitude' => 103.2022,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'location' => 'Battambang, Banan District, Kantueu Commune, Kantueu Village',
            'latitude' => 13.0957,
            'longitude' => 103.2022,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/farmer/farms')
            ->assertOk()
            ->assertJsonPath('0.location', 'Battambang, Banan District, Kantueu Commune, Kantueu Village')
            ->assertJsonPath('0.latitude', 13.0957)
            ->assertJsonPath('0.longitude', 103.2022);
    }
}
