<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const TOKEN_LIFETIME_DAYS = 30;

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:4096'],
        ]);

        $email = Str::lower(trim($credentials['email']));
        $key = hash('sha256', $email.'|'.(string) $request->ip());

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json([
                'message' => 'Too many login attempts. Please try again later.',
            ], 429)->header('Retry-After', (string) RateLimiter::availableIn($key))
                ->header('Cache-Control', 'no-store, private');
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            RateLimiter::hit($key, 60);

            return response()->json([
                'message' => 'The supplied credentials are invalid.',
            ], 401)->header('Cache-Control', 'no-store, private');
        }

        RateLimiter::clear($key);

        $expiresAt = now()->addDays(self::TOKEN_LIFETIME_DAYS);
        $issuedToken = $user->createToken('android', ['*'], $expiresAt);

        return response()->json([
            'data' => [
                'token' => $issuedToken->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt->toIso8601String(),
                'user' => $this->userPayload($user),
            ],
        ])->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    public function logout(Request $request): JsonResponse
    {
        $currentToken = $request->user()->currentAccessToken();

        if ($currentToken instanceof PersonalAccessToken) {
            $currentToken->delete();
        }

        return response()->json([
            'message' => 'Signed out successfully.',
        ])->header('Cache-Control', 'no-store, private');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->userPayload($request->user()),
        ])->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    /**
     * Keep the mobile identity payload explicit and free of credential fields.
     *
     * @return array{id: int|string, fullname: string, email: string, base_currency: string, is_active: bool}
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->getKey(),
            'fullname' => (string) $user->fullname,
            'email' => (string) $user->email,
            'base_currency' => (string) $user->base_currency,
            'is_active' => (bool) $user->is_active,
        ];
    }
}
