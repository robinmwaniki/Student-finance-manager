<?php

namespace Tests\Feature;

use App\Jobs\DeliverUserNotificationEmail;
use App\Mail\UserNotificationMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NotificationDeliveryPreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_save_private_notification_delivery_preferences(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->put(route('settings.notifications.update'), [
            'email' => [
                'bill_reminders' => '1',
                'budget_alerts' => '1',
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([
            'email' => [
                'bill_reminders' => true,
                'budget_alerts' => true,
                'recurring_processing' => false,
                'account_security' => false,
            ],
        ], $user->fresh()->notification_preferences);
    }

    public function test_notification_preferences_are_not_visible_or_editable_by_another_user(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();

        $this->actingAs($owner)->put(route('settings.notifications.update'), [
            'email' => ['budget_alerts' => '1'],
        ])->assertRedirect();

        $this->flushSession();

        $this->actingAs($other)->get(route('settings.index'))
            ->assertOk()
            ->assertDontSee($owner->email);

        $this->assertFalse((bool) data_get($other->fresh()->notification_preferences, 'email.budget_alerts', false));
    }

    public function test_email_delivery_job_skips_when_mail_transport_is_not_configured(): void
    {
        $user = $this->makeUser([
            'email_verified_at' => now(),
            'notification_preferences' => [
                'email' => [
                    'bill_reminders' => true,
                    'budget_alerts' => true,
                    'recurring_processing' => true,
                    'account_security' => true,
                ],
            ],
        ]);
        $notification = $user->userNotifications()->create([
            'message' => 'Your budget is nearly exhausted.',
            'status' => 'unread',
            'type' => 'budget_threshold',
        ]);

        config(['mail.default' => 'log', 'mail.from.address' => 'hello@example.com']);

        (new DeliverUserNotificationEmail($notification->id))->handle();

        $this->assertDatabaseMissing('notification_deliveries', [
            'user_notification_id' => $notification->id,
            'channel' => 'email',
        ]);
    }

    public function test_new_eloquent_notifications_dispatch_delivery_after_commit(): void
    {
        Bus::fake();
        $user = $this->makeUser([
            'email_verified_at' => now(),
            'notification_preferences' => ['email' => ['bill_reminders' => true]],
        ]);
        $user->userNotifications()->create([
            'message' => 'A bill is due soon.',
            'status' => 'unread',
            'type' => 'bill_reminder',
        ]);

        Bus::assertDispatched(DeliverUserNotificationEmail::class);
    }

    public function test_opted_in_verified_user_receives_one_email_for_a_notification(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.from.address' => 'finance@example.test']);
        $user = $this->makeUser([
            'email_verified_at' => now(),
            'notification_preferences' => ['email' => ['budget_alerts' => true]],
        ]);
        $notification = $user->userNotifications()->create([
            'message' => 'Your Food budget reached 80%.',
            'status' => 'unread',
            'type' => 'budget_threshold',
        ]);

        (new DeliverUserNotificationEmail($notification->id))->handle();
        (new DeliverUserNotificationEmail($notification->id))->handle();

        Mail::assertSent(UserNotificationMail::class, 1);
        $this->assertDatabaseHas('notification_deliveries', [
            'user_notification_id' => $notification->id,
            'channel' => 'email',
            'status' => 'sent',
            'attempts' => 1,
        ]);
    }

    public function test_sound_effects_preference_is_opt_in_persisted_and_preserves_email_preferences(): void
    {
        $user = $this->makeUser([
            'notification_preferences' => ['email' => ['budget_alerts' => true]],
        ]);

        $this->actingAs($user)->put(route('settings.notifications.update'), [
            'email' => ['budget_alerts' => '1'],
            'sound_effects' => ['enabled' => '1'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $preferences = $user->fresh()->notification_preferences;
        $this->assertTrue(data_get($preferences, 'sound_effects.enabled'));
        $this->assertTrue(data_get($preferences, 'email.budget_alerts'));

        $this->actingAs($user)->get(route('settings.index'))
            ->assertOk()
            ->assertSee('Enable in-app sound effects')
            ->assertSee('Preview sound');
    }

    public function test_sound_effects_are_disabled_by_default_and_private_to_each_user(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();

        $this->actingAs($owner)->get(route('settings.index'))
            ->assertOk()
            ->assertSee('Enable in-app sound effects')
            ->assertDontSee('name="sound_effects[enabled]" value="1" checked', false);

        $this->actingAs($owner)->put(route('settings.notifications.update'), [
            'sound_effects' => ['enabled' => '1'],
        ])->assertRedirect();

        $this->assertTrue(data_get($owner->fresh()->notification_preferences, 'sound_effects.enabled'));
        $this->assertFalse((bool) data_get($other->fresh()->notification_preferences, 'sound_effects.enabled', false));
    }

    public function test_sound_effects_client_maps_financial_events_and_guards_duplicate_playback(): void
    {
        $script = file_get_contents(public_path('finance-sound-effects.js'));

        foreach ([
            'income_saved',
            'expense_saved',
            'budget_threshold',
            'budget_exceeded',
            'savings_goal_reached',
            'sync_complete',
            'operation_failed',
        ] as $event) {
            $this->assertStringContainsString($event, $script);
        }

        $this->assertStringContainsString('dedupeWindowMs', $script);
        $this->assertStringContainsString('!enabled', $script);
        $this->assertStringContainsString('|| playing', $script);
        $this->assertStringContainsString("finance:sound", $script);
    }

    private function makeUser(array $overrides = []): User
    {
        static $counter = 0;
        $counter++;

        $emailVerifiedAt = $overrides['email_verified_at'] ?? null;
        unset($overrides['email_verified_at']);

        $user = User::create(array_merge([
            'fullname' => 'Notification User',
            'email' => 'notification-'.$counter.'-'.uniqid().'@example.test',
            'password' => 'StrongPassword123',
        ], $overrides));

        if ($emailVerifiedAt) {
            $user->forceFill(['email_verified_at' => $emailVerifiedAt])->save();
        }

        return $user;
    }
}
