<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_visitor_can_register_and_is_authenticated(): void
    {
        $response = $this->post(route('register'), [
            'fullname' => 'Test Student',
            'email' => 'student@example.test',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'fullname' => 'Test Student',
            'email' => 'student@example.test',
        ]);
    }

    public function test_registration_rejects_duplicate_email_addresses(): void
    {
        User::create([
            'fullname' => 'Existing Student',
            'email' => 'existing@example.test',
            'password' => 'StrongPassword123',
        ]);

        $response = $this->from(route('register'))->post(route('register'), [
            'fullname' => 'Another Student',
            'email' => 'existing@example.test',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
        ]);

        $response->assertRedirect(route('register'));
        $response->assertSessionHasErrors('email');
        $this->assertDatabaseCount('users', 1);
    }

    public function test_registration_requires_a_strong_confirmed_password(): void
    {
        $response = $this->from(route('register'))->post(route('register'), [
            'fullname' => 'Test Student',
            'email' => 'student@example.test',
            'password' => 'weak',
            'password_confirmation' => 'different',
        ]);

        $response->assertRedirect(route('register'));
        $response->assertSessionHasErrors('password');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_registered_user_can_sign_in_and_sign_out(): void
    {
        $user = User::create([
            'fullname' => 'Test Student',
            'email' => 'student@example.test',
            'password' => 'StrongPassword123',
        ]);

        $this->post(route('login'), [
            'email' => 'student@example.test',
            'password' => 'StrongPassword123',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $signInEvent = AuditEvent::query()->where('user_id', $user->id)->where('action', 'signed_in')->firstOrFail();
        $this->assertSame('Account', $signInEvent->subject_type);
        $this->assertSame((string) $user->id, $signInEvent->subject_id);
        $this->assertSame([], $signInEvent->changed_fields);

        $this->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseHas('audit_events', ['user_id' => $user->id, 'action' => 'signed_out']);
        $this->assertSame(2, AuditEvent::query()->where('user_id', $user->id)->count());
        $this->actingAs($user)->get(route('activity.index'))
            ->assertOk()
            ->assertSee('Signed In')
            ->assertSee('Signed Out')
            ->assertSee('Account #'.$user->id);
    }

    public function test_password_reset_records_only_a_safe_account_audit_event(): void
    {
        $user = User::create([
            'fullname' => 'Test Student',
            'email' => 'reset-audit@example.test',
            'password' => 'StrongPassword123',
        ]);
        $token = Password::createToken($user);

        $this->post(route('password.store'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'ResetStrongPassword456',
            'password_confirmation' => 'ResetStrongPassword456',
        ])->assertRedirect(route('login'))->assertSessionHas('success');

        $this->assertTrue(Hash::check('ResetStrongPassword456', $user->fresh()->password));
        $event = AuditEvent::query()->where('user_id', $user->id)->where('action', 'password_reset')->firstOrFail();
        $this->assertSame(['password'], $event->changed_fields);
        $serialized = json_encode($event->toArray());
        $this->assertStringNotContainsString('ResetStrongPassword456', $serialized);
        $this->assertStringNotContainsString($token, $serialized);
    }

    public function test_invalid_credentials_do_not_authenticate_a_user(): void
    {
        User::create([
            'fullname' => 'Test Student',
            'email' => 'student@example.test',
            'password' => 'StrongPassword123',
        ]);

        $response = $this->from(route('login'))->post(route('login'), [
            'email' => 'student@example.test',
            'password' => 'incorrect-password',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_authenticated_user_can_return_to_the_public_homepage_and_sees_navigation_actions(): void
    {
        $user = User::create([
            'fullname' => 'Test Student',
            'email' => 'home-navigation@example.test',
            'password' => 'StrongPassword123',
        ]);

        $this->actingAs($user)->get(route('home'))
            ->assertOk()
            ->assertSee('Make your money')
            ->assertSee('Open your dashboard')
            ->assertSee('Log out');

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Homepage')
            ->assertSee('Log out')
            ->assertSee('Transactions')
            ->assertSee('Planning')
            ->assertSee('Goals &amp; obligations', false)
            ->assertSee('Insights')
            ->assertSee('More tools')
            ->assertSee('Account')
            ->assertSee('Import transactions')
            ->assertSee('Financial insights')
            ->assertSee('Households')
            ->assertSee('Journal');
    }

    public function test_guests_are_redirected_away_from_the_dashboard(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_deactivated_user_cannot_use_an_existing_authenticated_session(): void
    {
        $user = User::create([
            'fullname' => 'Inactive Student',
            'email' => 'inactive@example.test',
            'password' => 'StrongPassword123',
            'is_active' => false,
        ]);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }
}
