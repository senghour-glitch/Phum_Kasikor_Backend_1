<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileImageUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_upload_and_retrieve_a_profile_image_url(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $token = $user->createToken('profile-image-test')->plainTextToken;

        $response = $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post('/api/profile/image', [
                'image' => $this->fakeJpeg(),
            ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Profile image uploaded successfully.')
            ->assertJsonStructure(['user' => ['id', 'profile_image']]);

        $storedPath = $user->fresh()->getRawOriginal('profile_image');
        $this->assertIsString($storedPath);
        Storage::disk('public')->assertExists($storedPath);
        $response->assertJsonPath(
            'user.profile_image',
            Storage::disk('public')->url($storedPath)
        );
    }

    public function test_profile_image_upload_requires_authentication(): void
    {
        $this->withHeader('Accept', 'application/json')
            ->post('/api/profile/image', [
                'image' => $this->fakeJpeg(),
            ])
            ->assertUnauthorized();
    }

    public function test_user_can_update_profile_contact_and_location_fields(): void
    {
        $user = User::factory()->create([
            'phone' => '0123456789',
            'phone_verified_at' => now(),
        ]);
        $token = $user->createToken('profile-update-test')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/profile', [
                'email' => 'updated@example.test',
                'phone' => '0987654321',
                'location' => 'Phnom Penh',
            ])
            ->assertOk()
            ->assertJsonPath('email', 'updated@example.test')
            ->assertJsonPath('phone', '0987654321')
            ->assertJsonPath('location', 'Phnom Penh')
            ->assertJsonPath('email_verified_at', null)
            ->assertJsonPath('phone_verified_at', null);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'updated@example.test',
            'phone' => '0987654321',
            'location' => 'Phnom Penh',
            'email_verified_at' => null,
            'phone_verified_at' => null,
        ]);
    }

    public function test_profile_update_rejects_an_email_or_phone_used_by_another_user(): void
    {
        $owner = User::factory()->create([
            'email' => 'existing@example.test',
            'phone' => '0123456789',
        ]);
        $user = User::factory()->create();
        $token = $user->createToken('profile-update-test')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/profile', [
                'email' => $owner->email,
                'phone' => $owner->phone,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone']);
    }

    public function test_profile_image_upload_rejects_unsupported_types_and_oversized_files(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $token = $user->createToken('profile-image-test')->plainTextToken;

        $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post('/api/profile/image', [
                'image' => UploadedFile::fake()->create('document.txt', 10, 'text/plain'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post('/api/profile/image', [
                'image' => UploadedFile::fake()->createWithContent(
                    'large.jpg',
                    file_get_contents(base_path('test_image.jpg')).str_repeat(' ', 2 * 1024 * 1024)
                ),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'profile_image' => null,
        ]);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_uploading_the_same_image_twice_does_not_store_a_duplicate(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $token = $user->createToken('profile-image-test')->plainTextToken;
        $upload = fn () => $this->withToken($token)
            ->withHeader('Accept', 'application/json')
            ->post('/api/profile/image', ['image' => $this->fakeJpeg()]);

        $upload()->assertOk();
        $storedPath = $user->fresh()->getRawOriginal('profile_image');
        $upload()->assertOk()
            ->assertJsonPath('message', 'Profile image is already up to date.');

        $this->assertSame($storedPath, $user->fresh()->getRawOriginal('profile_image'));
        $this->assertCount(1, Storage::disk('public')->allFiles());
    }

    public function test_user_can_remove_a_profile_image_and_its_public_file(): void
    {
        Storage::fake('public');

        $path = 'profile-images/existing.jpg';
        Storage::disk('public')->put($path, file_get_contents(base_path('test_image.jpg')));
        $user = User::factory()->create(['profile_image' => $path]);
        $token = $user->createToken('profile-image-test')->plainTextToken;

        $this->withToken($token)
            ->deleteJson('/api/profile/image')
            ->assertOk()
            ->assertJsonPath('message', 'Profile image removed successfully.')
            ->assertJsonPath('user.profile_image', null);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'profile_image' => null,
        ]);
        Storage::disk('public')->assertMissing($path);
    }

    private function fakeJpeg(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'profile.jpg',
            file_get_contents(base_path('test_image.jpg'))
        );
    }
}
