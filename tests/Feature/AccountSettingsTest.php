<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_update_profile_and_replace_avatar_safely(): void
    {
        Storage::fake('public');
        $oldAvatar = UploadedFile::fake()->image('old-avatar.png')->store('avatars', 'public');
        $user = $this->makeUser(['avatar' => $oldAvatar]);

        $this->actingAs($user)->put(route('settings.profile.update'), [
            'fullname' => 'Updated Student',
            'avatar' => UploadedFile::fake()->image('new-avatar.png', 400, 400),
        ])->assertRedirect()
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertSame('Updated Student', $user->fullname);
        $this->assertNotSame($oldAvatar, $user->avatar);
        $this->assertStringStartsWith('avatars/', $user->avatar);
        Storage::disk('public')->assertExists($user->avatar);
        Storage::disk('public')->assertMissing($oldAvatar);
    }

    public function test_profile_avatar_rejects_svg_and_non_image_uploads(): void
    {
        Storage::fake('public');
        $user = $this->makeUser();

        $this->actingAs($user)->from(route('settings.index'))->put(route('settings.profile.update'), [
            'fullname' => 'Student User',
            'avatar' => UploadedFile::fake()->create('avatar.svg', 10, 'image/svg+xml'),
        ])->assertRedirect(route('settings.index'))
            ->assertSessionHasErrors('avatar');

        $this->assertNull($user->fresh()->avatar);
        $this->assertSame([], Storage::disk('public')->allFiles('avatars'));
    }

    public function test_profile_validation_rejects_invalid_name_without_changing_email(): void
    {
        $user = $this->makeUser();
        $originalEmail = $user->email;

        $this->actingAs($user)->put(route('settings.profile.update'), [
            'fullname' => str_repeat('x', 101),
            'email' => 'changed@example.test',
        ])->assertSessionHasErrors('fullname');

        $this->assertSame($originalEmail, $user->fresh()->email);
        $this->assertSame('Student User', $user->fresh()->fullname);
    }

    public function test_password_change_requires_current_password_and_invalidates_current_session(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->put(route('settings.password.update'), [
            'current_password' => 'StrongPassword123',
            'password' => 'NewStrongPassword456',
            'password_confirmation' => 'NewStrongPassword456',
        ])->assertRedirect(route('login'))
            ->assertSessionHas('success');

        $this->assertGuest();
        $this->assertTrue(Hash::check('NewStrongPassword456', $user->fresh()->password));
        $this->assertFalse(Hash::check('StrongPassword123', $user->fresh()->password));
        $event = AuditEvent::query()->where('user_id', $user->id)->where('action', 'password_changed')->firstOrFail();
        $this->assertSame(['password'], $event->changed_fields);
        $this->assertStringNotContainsString('NewStrongPassword456', json_encode($event->toArray()));
        $this->assertStringNotContainsString('StrongPassword123', json_encode($event->toArray()));
    }

    public function test_password_change_rejects_an_incorrect_current_password(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->from(route('settings.index'))->put(route('settings.password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'NewStrongPassword456',
            'password_confirmation' => 'NewStrongPassword456',
        ])->assertRedirect(route('settings.index'))
            ->assertSessionHasErrors('current_password');

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Hash::check('StrongPassword123', $user->fresh()->password));
    }

    public function test_theme_and_dashboard_preferences_are_persisted_and_applied(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->put(route('settings.preferences.update'), [
            'theme' => 'dark',
        ])->assertRedirect()
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertSame('dark', $user->theme);
        $this->assertSame([
            'show_daily_quote' => false,
            'show_weather' => false,
            'show_forecast' => false,
            'show_recommendations' => false,
        ], $user->dashboard_preferences);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Daily reminder')
            ->assertDontSee('Weather · optional')
            ->assertDontSee('Cash-flow estimate')
            ->assertDontSee('Rule-based financial suggestions');

        $this->actingAs($user)->get(route('settings.index'))
            ->assertOk()
            ->assertSee('Appearance & dashboard', false)
            ->assertSee('Show financial recommendations')
            ->assertSee('Permanently delete account');
    }

    public function test_all_four_appearance_themes_are_accepted_and_rendered(): void
    {
        $user = $this->makeUser();

        foreach (['light', 'dark', 'blue', 'red'] as $theme) {
            $this->actingAs($user)->put(route('settings.preferences.update'), [
                'theme' => $theme,
                'show_daily_quote' => '1',
                'show_weather' => '1',
                'show_forecast' => '1',
            ])->assertRedirect()->assertSessionHasNoErrors();

            $this->assertSame($theme, $user->fresh()->theme);

            $this->actingAs($user)->get(route('dashboard'))
                ->assertOk()
                ->assertSee('data-theme="'.$theme.'"', false);
        }
    }

    public function test_settings_page_requires_authentication(): void
    {
        $this->get(route('settings.index'))->assertRedirect(route('login'));
    }

    public function test_account_deletion_requires_password_and_exact_confirmation(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->from(route('settings.index'))->delete(route('settings.account.destroy'), [
            'current_password' => 'StrongPassword123',
            'confirmation' => 'delete',
        ])->assertRedirect(route('settings.index'))
            ->assertSessionHasErrors('confirmation');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_account_deletion_removes_owned_financial_records_avatar_and_orphanable_achievements(): void
    {
        Storage::fake('public');
        $avatar = 'avatars/account-delete-test.jpg';
        Storage::disk('public')->put($avatar, 'fake-image');
        $user = $this->makeUser(['avatar' => $avatar]);
        $other = $this->makeUser(['email' => 'other-settings@example.test']);

        DB::table('income')->insert([
            'user_id' => $user->id,
            'amount' => '1000.00',
            'source' => 'Salary',
            'transaction_date' => '2026-11-19',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('expenses')->insert([
            'user_id' => $user->id,
            'category' => 'Food',
            'amount' => '250.00',
            'transaction_date' => '2026-11-19',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('budgets')->insert([
            'user_id' => $user->id,
            'category' => 'Food',
            'amount' => '500.00',
            'budget_month' => '2026-11',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user->achievements()->create([
            'code' => 'first_income',
            'title' => 'First income',
            'description' => 'Recorded income',
            'points' => 15,
            'unlocked_at' => now(),
        ]);
        DB::table('user_notifications')->insert([
            'user_id' => $user->id,
            'message' => 'Private notification',
            'status' => 'unread',
            'type' => 'general',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('income')->insert([
            'user_id' => $other->id,
            'amount' => '900.00',
            'source' => 'Other salary',
            'transaction_date' => '2026-11-19',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)->delete(route('settings.account.destroy'), [
            'current_password' => 'StrongPassword123',
            'confirmation' => 'DELETE',
        ])->assertRedirect(route('home'))
            ->assertSessionHas('success');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('income', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('expenses', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('budgets', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('achievements', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $user->id]);
        $this->assertDatabaseHas('income', ['user_id' => $other->id, 'source' => 'Other salary']);
        Storage::disk('public')->assertMissing($avatar);
    }

    public function test_sound_effects_are_disabled_by_default_and_preference_is_persisted_per_user(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get(route('settings.index'))
            ->assertOk()
            ->assertSee('Sound effects')
            ->assertSee('data-sound-enabled="0"', false);

        $this->actingAs($user)->put(route('settings.sounds.update'), [
            'sound' => ['enabled' => '1'],
        ])->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(['enabled' => true], data_get($user->fresh()->notification_preferences, 'sound'));

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-sound-enabled="1"', false);

        $this->actingAs($user)->put(route('settings.sounds.update'), [
            'sound' => ['enabled' => '0'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(['enabled' => false], data_get($user->fresh()->notification_preferences, 'sound'));
        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-sound-enabled="0"', false);
    }

    public function test_sound_effects_preference_rejects_invalid_values(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->from(route('settings.index'))->put(route('settings.sounds.update'), [
            'sound' => ['enabled' => 'sometimes'],
        ])->assertRedirect(route('settings.index'))
            ->assertSessionHasErrors('sound.enabled');

        $this->assertNull($user->fresh()->notification_preferences);
    }

    public function test_sound_effect_script_maps_supported_events_and_uses_no_external_audio_assets(): void
    {
        $script = file_get_contents(public_path('sound-effects.js'));

        $this->assertIsString($script);
        foreach ([
            'income_saved',
            'expense_saved',
            'budget_threshold',
            'budget_exceeded',
            'savings_goal_reached',
            'sync_completed',
            'operation_failed',
        ] as $event) {
            $this->assertStringContainsString($event, $script);
        }
        $this->assertStringContainsString('AudioContext', $script);
        $this->assertStringContainsString('sfm:sound', $script);
        $this->assertStringContainsString('if (!patterns[eventName] || (!enabled && !options.force))', $script);
        $this->assertStringContainsString('recentlyPlayed.get(eventId)', $script);
    }

    public function test_reporting_currency_change_is_authenticated_validated_and_audited(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->put(route('settings.currency.update'), [
            'base_currency' => 'usd',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('USD', $user->fresh()->base_currency);
        $event = AuditEvent::query()->where('user_id', $user->id)
            ->where('action', 'base_currency_changed')->firstOrFail();
        $this->assertSame(['base_currency'], $event->changed_fields);
    }

    public function test_reporting_currency_rejects_unsupported_codes_without_mutation_or_audit(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->from(route('settings.index'))
            ->put(route('settings.currency.update'), ['base_currency' => 'XYZ'])
            ->assertRedirect(route('settings.index'))->assertSessionHasErrors('base_currency');

        $this->assertSame('KES', $user->fresh()->base_currency);
        $this->assertDatabaseMissing('audit_events', [
            'user_id' => $user->id,
            'action' => 'base_currency_changed',
        ]);
    }

    public function test_same_reporting_currency_does_not_create_audit_event(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->put(route('settings.currency.update'), [
            'base_currency' => 'KES',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseMissing('audit_events', [
            'user_id' => $user->id,
            'action' => 'base_currency_changed',
        ]);
    }

    public function test_settings_page_exposes_supported_reporting_currencies(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get(route('settings.index'))
            ->assertOk()
            ->assertSee('Reporting currency')
            ->assertSee('name="base_currency"', false)
            ->assertSee('value="USD"', false)
            ->assertSee('value="KES"', false);
    }

    public function test_reporting_currency_change_preserves_existing_income_expense_budget_and_recurring_snapshots(): void
    {
        $user = $this->makeUser();
        $income = $user->income()->create([
            'source' => 'Salary',
            'amount' => '1500.00',
            'transaction_date' => '2026-12-01',
        ]);
        $expense = $user->expenses()->create([
            'category' => 'Food',
            'amount' => '250.00',
            'transaction_date' => '2026-12-02',
        ]);
        $budget = $user->budgets()->create([
            'category' => 'Food',
            'amount' => '500.00',
            'budget_month' => '2026-12',
            'date' => '2026-12-01',
        ]);
        $saving = $user->savings()->create([
            'goal' => 'Emergency fund',
            'amount' => '100.00',
            'transaction_date' => '2026-12-03',
            'savings_month' => '2026-12',
        ]);
        $recurring = $user->recurringTransactions()->create([
            'type' => 'expense',
            'category' => 'Subscriptions',
            'amount' => '50.00',
            'frequency' => 'monthly',
            'next_due' => '2027-01-01',
        ]);

        $this->actingAs($user)->put(route('settings.currency.update'), [
            'base_currency' => 'USD',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('USD', $user->fresh()->base_currency);
        $this->assertSame('KES', $income->fresh()->base_currency);
        $this->assertSame('KES', $expense->fresh()->base_currency);
        $this->assertSame('KES', $budget->fresh()->base_currency);
        $this->assertSame('KES', $saving->fresh()->base_currency);
        $this->assertSame('KES', $recurring->fresh()->base_currency);
    }

    private function makeUser(array $overrides = []): User
    {
        static $counter = 0;
        $counter++;

        return User::create(array_merge([
            'fullname' => 'Student User',
            'email' => 'settings-'.$counter.'-'.Str::uuid().'@example.test',
            'password' => 'StrongPassword123',
        ], $overrides));
    }

    public function test_account_deactivation_requires_password_and_exact_confirmation(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->from(route('settings.index'))->post(route('settings.account.deactivate'), [
            'current_password' => 'StrongPassword123',
            'confirmation' => 'deactivate',
        ])->assertRedirect(route('settings.index'))->assertSessionHasErrors('confirmation');

        $this->assertTrue($user->fresh()->is_active);
        $this->assertAuthenticatedAs($user);
    }

    public function test_account_deactivation_preserves_financial_records_and_blocks_sign_in(): void
    {
        $user = $this->makeUser();
        DB::table('income')->insert([
            'user_id' => $user->id,
            'amount' => '1500.00',
            'source' => 'Salary',
            'transaction_date' => '2026-11-19',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)->post(route('settings.account.deactivate'), [
            'current_password' => 'StrongPassword123',
            'confirmation' => 'DEACTIVATE',
        ])->assertRedirect(route('login'))->assertSessionHas('success');

        $this->assertGuest();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_active' => false]);
        $this->assertDatabaseHas('income', ['user_id' => $user->id, 'source' => 'Salary']);
        $this->assertDatabaseHas('audit_events', [
            'user_id' => $user->id,
            'action' => 'account_deactivated',
            'subject_type' => 'Account',
            'subject_id' => (string) $user->id,
        ]);

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'StrongPassword123',
        ])->assertRedirect(route('home'))->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
