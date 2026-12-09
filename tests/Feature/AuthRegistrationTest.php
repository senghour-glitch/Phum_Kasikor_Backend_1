<?php

namespace Tests\Feature;

use App\Mail\RegistrationVerificationMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_flutter_registration_payload_returns_user_and_sanctum_token(): void
    {
        Http::fake();
        Mail::fake();

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Flutter Test User',
            'email' => 'flutter-registration@example.test',
            'phone' => '0123456789',
            'password' => 'test-password-123',
            'password_confirmation' => 'test-password-123',
            'terms' => true,
        ]);

        $response
            ->assertCreated()
            ->assertJsonStructure([
                'user' => ['id', 'name', 'email', 'phone'],
                'token',
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'flutter-registration@example.test',
            'phone' => '0123456789',
        ]);

        $storedPassword = DB::table('users')
            ->where('phone', '0123456789')
            ->value('password');
        $this->assertIsString($storedPassword);
        $this->assertTrue(Hash::check('test-password-123', $storedPassword));
        $this->assertNotSame('test-password-123', $storedPassword);

        Mail::assertSent(RegistrationVerificationMail::class, function (RegistrationVerificationMail $mail): bool {
            return $mail->hasTo('flutter-registration@example.test') && $mail->code !== '';
        });

        $token = $response->json('token');

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'flutter-registration@example.test');

        $this->withToken($token)
            ->getJson('/api/customer/products')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/customer/categories')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/farmer/farms')
            ->assertForbidden();

        $this->postJson('/api/auth/login', [
            'phone' => '0123456789',
            'password' => 'incorrect-password',
        ])->assertUnauthorized();

        $login = $this->postJson('/api/auth/login', [
            'phone' => '0123456789',
            'password' => 'test-password-123',
        ])->assertOk()->assertJsonStructure(['user' => ['id', 'phone'], 'token']);

        $loginToken = $login->json('token');
        $this->assertNotEmpty($loginToken);

        $this->withToken($loginToken)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.phone', '0123456789');

    }

    public function test_logout_revokes_the_current_sanctum_token(): void
    {
        Http::fake();

        $registration = $this->postJson('/api/auth/register', [
            'name' => 'Logout Test User',
            'email' => 'logout-test@example.test',
            'password' => 'test-password-123',
            'password_confirmation' => 'test-password-123',
            'terms' => true,
        ])->assertCreated();

        $token = $registration->json('token');
        $tokenId = explode('|', $token, 2)[0];

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logged out');

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $tokenId,
        ]);
    }

    public function test_registration_rejects_missing_required_fields_with_json_validation_errors(): void
    {
        $this->postJson('/api/auth/register', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'name', 'email', 'phone', 'password', 'terms',
            ]);
    }

    public function test_registration_is_not_available_over_get(): void
    {
        $this->getJson('/api/auth/register')->assertMethodNotAllowed();
    }

    public function test_phone_registration_sends_a_cambodian_number_to_mocean(): void
    {
        config()->set('services.mocean.token', 'test-token');
        Http::fake([
            'https://rest.moceanapi.com/*' => Http::response(['status' => '0'], 200),
        ]);

        $this->postJson('/api/auth/register', [
            'name' => 'Phone Registration User',
            'phone' => '0123456789',
            'password' => 'test-password-123',
            'password_confirmation' => 'test-password-123',
            'terms' => true,
        ])->assertCreated();

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://rest.moceanapi.com/rest/2/sms'
                && $request['mocean-to'] === '855123456789';
        });

        $this->assertDatabaseHas('users', [
            'phone' => '0123456789',
        ]);
    }

    public function test_failed_phone_delivery_does_not_create_a_partial_registration(): void
    {
        config()->set('services.mocean.token', 'test-token');
        Http::fake([
            'https://rest.moceanapi.com/*' => Http::response(['message' => 'Unavailable'], 503),
        ]);

        $this->postJson('/api/auth/register', [
            'name' => 'Failed Phone Registration User',
            'phone' => '0123456789',
            'password' => 'test-password-123',
            'password_confirmation' => 'test-password-123',
            'terms' => true,
        ])->assertStatus(503)->assertJsonPath(
            'message',
            'Unable to send the verification code. Please try again.'
        );

        $this->assertDatabaseMissing('users', [
            'phone' => '0123456789',
        ]);
        $this->assertDatabaseCount('user_verifications', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_email_verification_code_is_one_time_use(): void
    {
        Http::fake();
        Mail::fake();

        $registration = $this->postJson('/api/auth/register', [
            'name' => 'Email Verification User',
            'email' => 'email-verification@example.test',
            'password' => 'test-password-123',
            'password_confirmation' => 'test-password-123',
            'terms' => true,
        ])->assertCreated();

        $mail = Mail::sent(RegistrationVerificationMail::class)->first();
        $userId = $registration->json('user.id');

        $this->postJson('/api/auth/verify', [
            'user_id' => $userId,
            'code' => $mail->code,
        ])->assertOk();

        $this->assertNotNull(DB::table('users')->where('id', $userId)->value('email_verified_at'));

        $this->postJson('/api/auth/verify', [
            'user_id' => $userId,
            'code' => $mail->code,
        ])->assertUnprocessable();
    }
}
