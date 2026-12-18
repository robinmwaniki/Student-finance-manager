<?php

namespace Tests\\Feature;

use App\\Models\\User;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Route;
use Tests\\TestCase;

class ApiActiveAccountMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('active.account')->get('/api/test-active-account', fn () => response()->json([
            'ok' => true,
        ]));
    }

    public function test_inactive_api_account_receives_json_forbidden_without_invalidating_web_session(): void
    {
        $user = User::create([
            'fullname' => 'Inactive Student',
            'email' => 'inactive-api@example.test',
            'password' => 'StrongPassword123',
            'is_active' => false,
        ]);

        $response = $this->actingAs($user)->getJson('/api/test-active-account');

        $response
            ->assertForbidden()
            ->assertJsonPath('message', 'This account is deactivated. Contact support to request reactivation.');

        $this->assertAuthenticatedAs($user);
    }
}
