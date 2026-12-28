<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_issues_a_hashed_expiring_bearer_token_without_creating_a_web_session(): void
    {
        $user = User::create([
            'fullname' => 'Android API User',
            'email' => 'android-api@example.test',
            'password' => 'StrongPassword123!',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'StrongPassword123!',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.email', $user->email)
            ->assertJsonMissingPath('data.user.password')
            ->assertJsonStructure([
                'data' => ['token', 'token_type', 'expires_at', 'user' => ['id', 'fullname', 'email', 'base_currency', 'is_active']],
            ]);

        $plainToken = (string) $response->json('data.token');
        $this->assertNotSame('', $plainToken);
        $this->assertGuest('web');

        $storedToken = PersonalAccessToken::query()->where('tokenable_id', $user->id)->firstOrFail();
        $tokenParts = explode('|', $plainToken, 2);
        $this->assertCount(2, $tokenParts);
        $this->assertStringStartsWith('sfm_', $tokenParts[1]);
        $this->assertSame(hash('sha256', $tokenParts[1]), $storedToken->token);
        $this->assertNotSame($tokenParts[1], $storedToken->token);
        $this->assertSame('android', $storedToken->name);
        $this->assertTrue($storedToken->expires_at->isFuture());
        $this->assertTrue($storedToken->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $response->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_invalid_and_deactivated_accounts_receive_the_same_authentication_error(): void
    {
        $inactive = User::create([
            'fullname' => 'Inactive Android User',
            'email' => 'inactive-api@example.test',
            'password' => 'StrongPassword123!',
            'is_active' => false,
        ]);

        $inactiveResponse = $this->postJson('/api/v1/auth/login', [
            'email' => $inactive->email,
            'password' => 'StrongPassword123!',
        ]);

        $unknownResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'missing-api@example.test',
            'password' => 'StrongPassword123!',
        ]);

        $inactiveResponse->assertUnauthorized()
            ->assertExactJson(['message' => 'The supplied credentials are invalid.']);
        $unknownResponse->assertUnauthorized()
            ->assertExactJson(['message' => 'The supplied credentials are invalid.']);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_is_rate_limited_per_account_and_client_address(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'rate-limited-api@example.test',
                'password' => 'WrongPassword123!',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'rate-limited-api@example.test',
            'password' => 'WrongPassword123!',
        ])->assertTooManyRequests()
            ->assertJsonPath('message', 'Too many login attempts. Please try again later.')
            ->assertHeader('Retry-After');

        $keys = DB::table('api_rate_limits')->pluck('key');
        $this->assertNotEmpty($keys);

        foreach ($keys as $key) {
            $this->assertStringNotContainsString('rate-limited-api@example.test', $key);
            $this->assertStringNotContainsString('127.0.0.1', $key);
        }
    }

    public function test_account_login_limit_applies_across_different_client_addresses(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($attempt + 1)])
                ->postJson('/api/v1/auth/login', [
                    'email' => 'distributed-attempts@example.test',
                    'password' => 'WrongPassword123!',
                ])->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25'])
            ->postJson('/api/v1/auth/login', [
                'email' => 'distributed-attempts@example.test',
                'password' => 'WrongPassword123!',
            ])->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }

    public function test_login_rate_limits_distinct_accounts_from_the_same_ip(): void
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'distinct-'.$attempt.'@example.test',
                'password' => 'WrongPassword123!',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'distinct-final@example.test',
            'password' => 'WrongPassword123!',
        ])->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }

    public function test_expired_shared_rate_limit_entries_are_pruned_in_bounded_batches(): void
    {
        DB::table('api_rate_limits')->insert([
            ['key' => 'expired-api-limit', 'value' => '1', 'expiration' => now()->subMinute()->timestamp],
            ['key' => 'active-api-limit', 'value' => '1', 'expiration' => now()->addMinute()->timestamp],
        ]);

        $this->artisan('api-rate-limits:prune', ['--limit' => 1])
            ->assertExitCode(0);

        $this->assertDatabaseMissing('api_rate_limits', ['key' => 'expired-api-limit']);
        $this->assertDatabaseHas('api_rate_limits', ['key' => 'active-api-limit']);
    }

    public function test_logout_revokes_the_presented_token_and_keeps_other_device_tokens(): void
    {
        $user = User::create([
            'fullname' => 'Scoped Logout User',
            'email' => 'scoped-logout@example.test',
            'password' => 'StrongPassword123!',
        ]);

        $current = $user->createToken('android');
        $other = $user->createToken('other-device');

        $this->withToken($current->plainTextToken)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $current->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $other->accessToken->id]);
    }

    public function test_me_requires_a_valid_token_and_returns_only_safe_user_fields(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();

        $user = User::create([
            'fullname' => 'Authenticated API User',
            'email' => 'authenticated-api@example.test',
            'password' => 'StrongPassword123!',
        ]);
        $token = $user->createToken('android');

        $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.fullname', 'Authenticated API User')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token');
    }

    public function test_deactivated_account_cannot_continue_using_an_existing_token(): void
    {
        $user = User::create([
            'fullname' => 'Deactivated Token User',
            'email' => 'deactivated-token@example.test',
            'password' => 'StrongPassword123!',
        ]);
        $token = $user->createToken('android');

        $user->forceFill(['is_active' => false])->save();

        $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertForbidden()
            ->assertJsonPath('message', 'This account is deactivated. Contact support to request reactivation.');
    }
}
