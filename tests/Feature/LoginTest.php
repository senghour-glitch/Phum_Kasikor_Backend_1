<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_accepts_the_phone_field_and_returns_a_sanctum_token(): void
    {
        $user = User::factory()->create([
            'phone' => '087307043',
            'password' => Hash::make('valid-password-123'),
        ]);

        $response = $this->postJson('/api/auth/login', [
            'phone' => '087307043',
            'password' => 'valid-password-123',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.phone', '087307043')
            ->assertJsonPath('user.profile_image', null)
            ->assertJsonStructure(['user', 'token']);

        $this->assertNotEmpty($response->json('token'));
    }

    public function test_login_returns_the_existing_profile_image_url_without_uploading(): void
    {
        Storage::fake('public');
        $imagePath = 'profile-images/login-avatar.jpg';
        Storage::disk('public')->put($imagePath, 'existing-image');

        User::factory()->create([
            'phone' => '087307043',
            'password' => Hash::make('valid-password-123'),
            'profile_image' => $imagePath,
        ]);

        $this->postJson('/api/auth/login', [
            'phone' => '087307043',
            'password' => 'valid-password-123',
        ])->assertOk()
            ->assertJsonPath(
                'user.profile_image',
                Storage::disk('public')->url($imagePath)
            );

        Storage::disk('public')->assertExists($imagePath);
    }

    public function test_login_requires_phone_instead_of_identifier(): void
    {
        $this->postJson('/api/auth/login', [
            'identifier' => '087307043',
            'password' => 'valid-password-123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_login_returns_a_clear_error_for_invalid_credentials(): void
    {
        User::factory()->create([
            'phone' => '087307043',
            'password' => Hash::make('valid-password-123'),
        ]);

        $this->postJson('/api/auth/login', [
            'phone' => '0120000000',
            'password' => 'valid-password-123',
        ])->assertUnauthorized()
            ->assertJsonPath('message', 'Invalid phone number or password.');

        $this->postJson('/api/auth/login', [
            'phone' => '087307043',
            'password' => 'incorrect-password',
        ])->assertUnauthorized()
            ->assertJsonPath('message', 'Invalid phone number or password.');
    }
}
