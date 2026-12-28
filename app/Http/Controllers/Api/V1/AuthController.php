<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const TOKEN_LIFETIME_DAYS = 30;

    private const ACCOUNT_LOGIN_LIMIT = 5;

    private const IP_LOGIN_LIMIT = 20;

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:4096'],
        ]);

        $email = Str::lower(trim($credentials['email']));
        $ip = (string) $request->ip();
        $accountKey = hash('sha256', 'api-login|account|'.$email.'|'.$ip);
        $ipKey = hash('sha256', 'api-login|ip|'.$ip);
        $limiter = new CacheRateLimiter(Cache::store(config('sanctum.rate_limit_store', 'api_rate_limits')));

        if ($limiter->tooManyAttempts($accountKey, self::ACCOUNT_LOGIN_LIMIT)
            || $limiter->tooManyAttempts($ipKey, self::IP_LOGIN_LIMIT)) {
            $retryAfter = max($limiter->availableIn($accountKey), $limiter->availableIn($ipKey));

            return response()->json([
                'message' => 'Too many login attempts. Please try again later.',
            ], 429)->header('Retry-After', (string) $retryAfter)
                ->header('Cache-Control', 'no-store, private');
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            $limiter->hit($accountKey, 60);
            $limiter->hit($ipKey, 60);

            return response()->json([
                'message' => 'The supplied credentials are invalid.',
            ], 401)->header('Cache-Control', 'no-store, private');
        }

        $limiter->clear($accountKey);
        $limiter->clear($ipKey);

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
