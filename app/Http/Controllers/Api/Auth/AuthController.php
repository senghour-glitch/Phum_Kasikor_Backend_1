<?php

namespace App\Http\Controllers\Api\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Mail\RegistrationVerificationMail;
use App\Models\PasswordResetToken;
use App\Models\User;
use App\Models\UserVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required_without:phone', 'nullable', 'email', 'unique:users,email'],
            'phone' => ['required_without:email', 'nullable', 'string', 'max:30', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'terms' => ['required', 'accepted'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $validated = $validator->validated();
        $email = $validated['email'] ?? null;
        $phone = $validated['phone'] ?? null;
        $verificationType = $email ? 'email' : 'phone';
        $verificationCode = (string) random_int(100000, 999999);

        try {
            $this->deliverVerificationCode($verificationType, $verificationCode, $email, $phone);
        } catch (\Throwable $exception) {
            Log::warning('Registration verification code delivery failed.', [
                'channel' => $verificationType,
                'exception' => $exception::class,
            ]);

            return response()->json([
                'message' => 'Unable to send the verification code. Please try again.',
            ], 503);
        }

        /** @var array{user: User, token: string} $registration */
        $registration = DB::transaction(function () use ($validated, $verificationType, $verificationCode): array {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'role' => UserRole::CUSTOMER,
                'password' => Hash::make($validated['password']),
            ]);

            UserVerification::create([
                'user_id' => $user->id,
                'type' => $verificationType,
                'code' => $verificationCode,
                'expires_at' => now()->addMinutes(15),
            ]);

            return [
                'user' => $user,
                'token' => $user->createToken('api-token')->plainTextToken,
            ];
        });

        return response()->json([
            'user' => $registration['user']->fresh(),
            'token' => $registration['token'],
        ], 201);
    }

    private function deliverVerificationCode(string $type, string $code, ?string $email, ?string $phone): void
    {
        if ($type === 'email' && $email !== null) {
            Mail::to($email)->send(new RegistrationVerificationMail($code));

            return;
        }

        $token = (string) config('services.mocean.token');

        if ($type !== 'phone' || $phone === null || $token === '') {
            throw new \RuntimeException('The configured verification delivery channel is unavailable.');
        }

        Http::withToken($token)
            ->asForm()
            ->timeout(10)
            ->post('https://rest.moceanapi.com/rest/2/sms', [
                'mocean-from' => 'MOCEAN',
                'mocean-to' => $this->formatCambodianPhoneNumber($phone),
                'mocean-text' => "Your Phum Kasikor verification code is {$code}",
            ])
            ->throw();
    }

    private function formatCambodianPhoneNumber(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '0')) {
            return '855'.substr($digits, 1);
        }

        return str_starts_with($digits, '855') ? $digits : '855'.$digits;
    }

    public function verify(Request $request)
    {
        $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'code' => ['required', 'string'],
        ]);

        // find the most recent verification code for this user that matches the code they typed in, but ONLY if the code is still active and hasn't expired yet.
        $verification = UserVerification::where('user_id', $request->user_id)
            ->where('code', $request->code)
            ->where('expires_at', '>=', now())
            ->latest('id')
            ->first();

        if (! $verification) {
            return response()->json(['message' => 'Invalid or expired code'], 422);
        }

        $user = User::findOrFail($request->user_id);

        if ($verification->type === 'email') {
            $user->email_verified_at = now();
        } else {
            $user->phone_verified_at = now();
        }

        DB::transaction(function () use ($user, $verification): void {
            $user->save();
            $verification->delete();
        });

        return response()->json(['message' => 'Verified', 'user' => $user]);
    }

    public function resendOtp(Request $request)
    {
        $request->validate([
            'user_id' => ['required', 'exists:users,id'],
        ]);

        $user = User::findOrFail($request->user_id);

        $type = $user->email && ! $user->email_verified_at ? 'email' : ($user->phone ? 'phone' : 'email');
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $email = $type === 'email' ? $user->email : null;
        $phone = $type === 'phone' ? $user->phone : null;

        try {
            $this->deliverVerificationCode($type, $code, $email, $phone);
        } catch (\Throwable $exception) {
            Log::warning('Resent verification code delivery failed.', [
                'channel' => $type,
                'exception' => $exception::class,
            ]);

            return response()->json([
                'message' => 'Unable to send the verification code. Please try again.',
            ], 503);
        }

        DB::transaction(function () use ($user, $type, $code): void {
            UserVerification::where('user_id', $user->id)
                ->where('type', $type)
                ->where('expires_at', '>=', now())
                ->delete();

            UserVerification::create([
                'user_id' => $user->id,
                'type' => $type,
                'code' => $code,
                'expires_at' => now()->addMinutes(10),
            ]);
        });

        return response()->json(['message' => 'OTP resent successfully']);
    }

    /**
     * Authenticate a user by phone number and return a Sanctum access token.
     */
    public function login(Request $request)
    {
        $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('phone', $request->string('phone')->trim()->toString())->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {

            return response()->json(['message' => 'Invalid phone number or password.'], 401);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out']);
    }

    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();

        if (! Hash::check($request->current_password, $user->password)) {
            return response()->json(['message' => 'Current password is incorrect'], 422);
        }

        $user->password = Hash::make($request->password);
        $user->save();

        return response()->json(['message' => 'Password changed successfully']);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => ['required_without:phone', 'nullable', 'email'],
            'phone' => ['required_without:email', 'nullable', 'string'],
        ]);

        $user = User::where('email', $request->email)
            ->orWhere('phone', $request->phone)
            ->first();

        if (! $user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $token = Str::random(60);

        PasswordResetToken::updateOrCreate(
            ['user_id' => $user->id],
            ['token' => Hash::make($token), 'expires_at' => now()->addMinutes(60)]
        );

        return response()->json(['message' => 'Reset token generated', 'token' => $token]);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $reset = PasswordResetToken::where('expires_at', '>=', now())->get()->first(function ($r) use ($request) {
            return Hash::check($request->token, $r->token);
        });

        if (! $reset) {
            return response()->json(['message' => 'Invalid or expired token'], 422);
        }

        $user = $reset->user;
        $user->password = Hash::make($request->password);
        $user->save();

        $reset->delete();

        return response()->json(['message' => 'Password reset successfully']);
    }
}
