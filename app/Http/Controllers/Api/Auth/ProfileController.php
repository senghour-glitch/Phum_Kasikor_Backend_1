<?php

namespace App\Http\Controllers\Api\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\JsonResponse;

class ProfileController extends Controller
{
    public function show(Request $request)
    {
        return $request->user();
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'nullable',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($request->user()->id),
            ],
            'phone' => [
                'sometimes',
                'nullable',
                'string',
                'max:30',
                Rule::unique('users', 'phone')->ignore($request->user()->id),
            ],
            'display_name' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string'],
            'location' => ['nullable', 'string', 'max:500'],
            'gender' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date'],
            'profile_image' => ['nullable', 'string', 'max:500'],
        ]);

        $user = $request->user();
        $emailChanged = array_key_exists('email', $data)
            && $data['email'] !== $user->email;
        $phoneChanged = array_key_exists('phone', $data)
            && $data['phone'] !== $user->phone;

        $user->fill($data);

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        if ($phoneChanged) {
            $user->phone_verified_at = null;
        }

        $user->save();

        return $user->fresh();
    }

    public function updateImage(Request $request): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $user = $request->user();
        $image = $request->file('image');
        $oldPath = $user->getRawOriginal('profile_image');
        $disk = Storage::disk('public');

        if ($this->isManagedProfileImagePath($oldPath) && $disk->exists($oldPath)) {
            $existingHash = hash('sha256', $disk->get($oldPath));
            $uploadHash = hash_file('sha256', $image->getRealPath());

            if (is_string($uploadHash) && hash_equals($existingHash, $uploadHash)) {
                return response()->json([
                    'message' => 'Profile image is already up to date.',
                    'user' => $user->fresh(),
                ]);
            }
        }

        $path = $image->store('profile-images', 'public');

        if (! is_string($path)) {
            return response()->json(['message' => 'The profile image could not be stored.'], 500);
        }

        try {
            $user->update(['profile_image' => $path]);
        } catch (\Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }

        if ($oldPath !== $path && $this->isManagedProfileImagePath($oldPath)) {
            $disk->delete($oldPath);
        }

        return response()->json([
            'message' => 'Profile image uploaded successfully.',
            'user' => $user->fresh(),
        ]);
    }

    public function removeImage(Request $request): JsonResponse
    {
        $user = $request->user();
        $oldPath = $user->getRawOriginal('profile_image');
        $user->update(['profile_image' => null]);

        if ($this->isManagedProfileImagePath($oldPath)) {
            Storage::disk('public')->delete($oldPath);
        }

        return response()->json([
            'message' => 'Profile image removed successfully.',
            'user' => $user->fresh(),
        ]);
    }

    private function isManagedProfileImagePath(?string $path): bool
    {
        return $path !== null
            && str_starts_with($path, 'profile-images/')
            && ! str_contains($path, '..');
    }

    public function chooseRole(Request $request)
    {
        $data = $request->validate([
            'role' => ['required', Rule::in([
                UserRole::CUSTOMER->value,
                UserRole::FARMER->value,
            ])],
        ]);

        $request->user()->update($data);

        return $request->user();
    }

    public function setupProfile(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string'],
            'gender' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date'],
            'profile_image' => ['nullable', 'string', 'max:500'],
            'farm_name' => ['nullable', 'string', 'max:255'], // farmer only
        ]);

        $user->update(collect($data)->except('farm_name')->toArray());

        // Farmers get a starter Farm record created from this one field;
        // full farm details (location, images, etc.) get filled in later
        // via the existing farmer/farms endpoints.
        if ($user->isFarmer() && ! empty($data['farm_name'])) {
            $farm = $user->farms()->first();

            if ($farm) {
                $farm->update(['farm_name' => $data['farm_name']]);
            } else {
                $user->farms()->create(['farm_name' => $data['farm_name']]);
            }
        }

        return $user->fresh();
    }

    public function setupLocation(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'province' => ['required', 'string', 'max:255'],
            'district' => ['nullable', 'string', 'max:255'],
            'commune' => ['nullable', 'string', 'max:255'],
            'village' => ['nullable', 'string', 'max:255'],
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
        ]);

        $location = collect([
            $data['province'],
            $data['district'] ?? null,
            $data['commune'] ?? null,
            $data['village'] ?? null,
        ])
            ->filter()
            ->implode(', ');

        // Save location to the user
        $user->update([
            'location' => $location,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
        ]);

        // Farmers also get their farm location updated
        if ($user->isFarmer()) {
            $farm = $user->farms()->first();

            if ($farm) {
                $farm->update([
                    'location' => $location,
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                ]);
            } else {
                $farm = $user->farms()->create([
                    'farm_name' => 'My Farm',
                    'location' => $location,
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                ]);
            }
        }

        return response()->json([
            'message' => 'Location saved successfully.',
            'user' => $user->fresh(),
            'farm' => $user->isFarmer()
                ? $user->farms()->first()?->fresh()
                : null,
        ]);
    }
}
