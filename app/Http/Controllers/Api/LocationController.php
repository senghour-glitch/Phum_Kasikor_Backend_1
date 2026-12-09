<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class LocationController extends Controller
{
    public function search(Request $request)
    {
        $data = $request->validate([
            'query' => ['required', 'string', 'min:2', 'max:200'],
            'language' => ['nullable', 'in:en,km'],
            'session_token' => ['nullable', 'string', 'max:128'],
        ]);

        $apiKey = config('services.google_maps.api_key');

        if (! is_string($apiKey) || trim($apiKey) === '') {
            return response()->json([
                'message' => 'Location search is not configured. Set GOOGLE_MAPS_SERVER_API_KEY on the Laravel server.',
            ], 503);
        }

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'X-Goog-Api-Key' => $apiKey,
                    'X-Goog-FieldMask' => 'suggestions.placePrediction.placeId,suggestions.placePrediction.text,suggestions.placePrediction.structuredFormat.mainText,suggestions.placePrediction.structuredFormat.secondaryText',
                ])
                ->post('https://places.googleapis.com/v1/places:autocomplete', [
                    'input' => $data['query'],
                    'includedRegionCodes' => ['KH'],
                    'languageCode' => $data['language'] ?? 'en',
                    'sessionToken' => $data['session_token'] ?? null,
                ]);

            if (! $response->successful()) {
                Log::warning('Google Places autocomplete request failed.', [
                    'status' => $response->status(),
                ]);

                return response()->json([
                    'message' => 'Location search is temporarily unavailable. Please retry.',
                ], 502);
            }

            $suggestions = collect($response->json('suggestions', []))
                ->map(static function (array $suggestion): ?array {
                    $prediction = $suggestion['placePrediction'] ?? null;
                    $placeId = $prediction['placeId'] ?? null;

                    if (! is_string($placeId) || $placeId === '') {
                        return null;
                    }

                    return [
                        'place_id' => $placeId,
                        'text' => data_get($prediction, 'text.text', ''),
                        'primary_text' => data_get($prediction, 'structuredFormat.mainText.text', ''),
                        'secondary_text' => data_get($prediction, 'structuredFormat.secondaryText.text', ''),
                    ];
                })
                ->filter()
                ->values();

            return response()->json(['suggestions' => $suggestions]);
        } catch (ConnectionException) {
            return response()->json([
                'message' => 'Location search could not connect. Check your connection and retry.',
            ], 502);
        } catch (\Throwable $exception) {
            Log::error('Google Places autocomplete failed.', [
                'exception' => $exception::class,
            ]);

            return response()->json([
                'message' => 'Location search is temporarily unavailable. Please retry.',
            ], 500);
        }
    }

    public function placeDetails(Request $request)
    {
        $data = $request->validate([
            'place_id' => ['required', 'string', 'max:255'],
            'session_token' => ['nullable', 'string', 'max:128'],
        ]);

        $apiKey = config('services.google_maps.api_key');

        if (! is_string($apiKey) || trim($apiKey) === '') {
            return response()->json([
                'message' => 'Location search is not configured. Set GOOGLE_MAPS_SERVER_API_KEY on the Laravel server.',
            ], 503);
        }

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'X-Goog-Api-Key' => $apiKey,
                    'X-Goog-FieldMask' => 'id,displayName,formattedAddress,location',
                ])
                ->get('https://places.googleapis.com/v1/places/'.rawurlencode($data['place_id']), [
                    'sessionToken' => $data['session_token'] ?? null,
                ]);

            if (! $response->successful()) {
                Log::warning('Google Places details request failed.', [
                    'status' => $response->status(),
                ]);

                return response()->json([
                    'message' => 'The selected place could not be loaded. Please choose another result.',
                ], 502);
            }

            $place = $response->json();
            $location = $place['location'] ?? null;

            if (! is_array($location) || ! isset($location['latitude'], $location['longitude'])) {
                return response()->json([
                    'message' => 'The selected place has no coordinates. Choose another result.',
                ], 422);
            }

            return response()->json([
                'place' => [
                    'place_id' => $place['id'] ?? $data['place_id'],
                    'name' => data_get($place, 'displayName.text'),
                    'formatted_address' => $place['formattedAddress'] ?? null,
                    'latitude' => (float) $location['latitude'],
                    'longitude' => (float) $location['longitude'],
                ],
            ]);
        } catch (ConnectionException) {
            return response()->json([
                'message' => 'The selected place could not be loaded. Check your connection and retry.',
            ], 502);
        } catch (\Throwable $exception) {
            Log::error('Google Places details request failed.', [
                'exception' => $exception::class,
            ]);

            return response()->json([
                'message' => 'The selected place could not be loaded. Please retry.',
            ], 500);
        }
    }

    /**
     * Reverse geocode latitude/longitude using OpenStreetMap Nominatim.
     *
     * POST /api/location/reverse-geocode
     *
     * Body:
     * {
     *     "latitude": 11.5564,
     *     "longitude": 104.9282
     * }
     */
    public function reverseGeocode(Request $request)
    {
        $data = $request->validate([
            'latitude' => [
                'required',
                'numeric',
                'between:-90,90',
            ],
            'longitude' => [
                'required',
                'numeric',
                'between:-180,180',
            ],
        ]);

        $latitude = (float) $data['latitude'];
        $longitude = (float) $data['longitude'];

        try {
            $caBundle = config('services.nominatim.ca_bundle');

            $response = Http::timeout(15)
                ->withOptions([
                    'verify' => is_string($caBundle) && is_file($caBundle)
                        ? $caBundle
                        : true,
                ])
                ->withHeaders([
                    'User-Agent' => 'PhumKasikor/1.0 (Laravel reverse geocoding)',
                    'Accept' => 'application/json',
                ])
                ->get(
                    config('services.nominatim.url'),
                    [
                        'lat' => $latitude,
                        'lon' => $longitude,
                        'format' => 'jsonv2',
                        'addressdetails' => 1,
                        'zoom' => 18,
                        'accept-language' => 'km,en',
                    ]
                );

            if (! $response->successful()) {
                Log::error('Nominatim Reverse Geocode HTTP Error', [
                    'status' => $response->status(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Unable to detect the address right now.',
                ], 502);
            }

            $result = $response->json();

            if (empty($result) || empty($result['address'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'No address was found for this location.',
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ], 404);
            }

            $address = $result['address'];

            /*
             * Cambodia's OpenStreetMap administrative hierarchy
             * is not always identical for every location.
             *
             * Therefore we use several fallbacks.
             */

            // ---------------------------------------------------------
            // PROVINCE
            // ---------------------------------------------------------

            $province = $this->firstValue($address, [
                'state',
                'province',
                'region',
            ]);

            // ---------------------------------------------------------
            // DISTRICT
            // ---------------------------------------------------------

            $district = $this->firstValue($address, [
                'state_district',
                'city_district',
                'district',
                'county',
                'borough',
            ]);

            // ---------------------------------------------------------
            // COMMUNE
            // ---------------------------------------------------------

            $commune = $this->firstValue($address, [
                'commune',
                'municipality',
                'suburb',
                'quarter',
                'neighbourhood',
                'neighborhood',
                'city_block',
            ]);
            $village = $this->firstValue($address, ['village', 'hamlet']);

            // ---------------------------------------------------------
            // FORMATTED ADDRESS
            // ---------------------------------------------------------

            $formattedAddress = $result['display_name'] ?? null;

            /*
             * Remove unnecessary null values.
             */
            $province = $this->cleanValue($province);
            $district = $this->cleanValue($district);
            $commune = $this->cleanValue($commune);
            $village = $this->cleanValue($village);
            $formattedAddress = $this->cleanValue($formattedAddress);

            // ---------------------------------------------------------
            // RESPONSE
            // ---------------------------------------------------------

            return response()->json([
                'success' => true,

                'location' => [
                    'latitude' => $latitude,
                    'longitude' => $longitude,

                    'province' => $province,
                    'district' => $district,
                    'commune' => $commune,
                    'village' => $village,

                    'formatted_address' => $formattedAddress,
                ],

                /*
                 * Keep the original OSM address available.
                 * This is useful for debugging if Cambodia's
                 * administrative hierarchy differs at a location.
                 */
                'address_details' => $address,
            ]);
        } catch (ConnectionException) {
            Log::warning('Reverse geocoding provider is unavailable.');

            return response()->json([
                'success' => false,
                'message' => 'The address service is temporarily unavailable. Please retry.',
            ], 502);
        } catch (\Throwable $e) {
            Log::error('Reverse geocoding failed.', [
                'exception' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to detect the address right now.',
            ], 500);
        }
    }

    /**
     * Return the first non-empty value from an address array.
     */
    private function firstValue(array $address, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (
                isset($address[$key]) &&
                is_string($address[$key]) &&
                trim($address[$key]) !== ''
            ) {
                return trim($address[$key]);
            }
        }

        return null;
    }

    /**
     * Clean an optional string value.
     */
    private function cleanValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
