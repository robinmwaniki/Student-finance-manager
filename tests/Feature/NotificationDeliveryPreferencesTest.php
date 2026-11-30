<?php

namespace Tests\Feature;

use App\Jobs\DeliverUserNotificationEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;\nuse Illuminate\Support\Facades\Mail;\nuse App\Mail\UserNotificationMail;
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
        $user = $this->makeUser();
        $user->userNotifications()->create([
            'message' => 'A bill is due soon.',
            'status' => 'unread',
            'type' => 'bill_reminder',
        ]);

        Bus::assertDispatched(DeliverUserNotificationEmail::class);
    }

    public function test_opted_in_verified_user_receives_one_email_for_a_notification(): void\n    {\n        Mail::fake();\n        config(['mail.default' => 'smtp', 'mail.from.address' => 'finance@example.test']);\n        $user = $this->makeUser([\n            'email_verified_at' => now(),\n            'notification_preferences' => ['email' => ['budget_alerts' => true]],\n        ]);\n        $notification = $user->userNotifications()->create([\n            'message' => 'Your Food budget reached 80%.',\n            'status' => 'unread',\n            'type' => 'budget_threshold',\n        ]);\n\n        (new DeliverUserNotificationEmail($notification->id))->handle();\n        (new DeliverUserNotificationEmail($notification->id))->handle();\n\n        Mail::assertSent(UserNotificationMail::class, 1);\n        $this->assertDatabaseHas('notification_deliveries', [\n            'user_notification_id' => $notification->id,\n            'channel' => 'email',\n            'status' => 'sent',\n            'attempts' => 1,\n        ]);\n    }\n\n    private function makeUser(array $overrides = []): User
    {
        static $counter = 0;
        $counter++;

        return User::create(array_merge([
            'fullname' => 'Notification User',
            'email' => 'notification-'.$counter.'-'.uniqid().'@example.test',
            'password' => 'StrongPassword123',
        ], $overrides));
    }
}
