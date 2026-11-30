<?php

namespace App\Jobs;

use App\Mail\UserNotificationMail;
use App\Models\UserNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class DeliverUserNotificationEmail implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $notificationId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'user-notification-email:'.$this->notificationId;
    }

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(): void
    {
        $notification = UserNotification::query()->with('user')->find($this->notificationId);
        $user = $notification?->user;

        if (! $notification || ! $user || ! $user->is_active || ! $user->email_verified_at) {
            return;
        }

        $category = match ($notification->type) {
            'bill_reminder' => 'bill_reminders',
            'budget_threshold' => 'budget_alerts',
            'recurring_transaction' => 'recurring_processing',
            'account_security', 'security' => 'account_security',
            default => null,
        };

        if (! $category || ! data_get($user->notification_preferences, 'email.'.$category, false)) {
            return;
        }

        $mailer = (string) config('mail.default');
        $from = (string) config('mail.from.address');

        if (in_array($mailer, ['log', 'array', ''], true) || $from === '' || $from === 'hello@example.com') {
            return;
        }

        $deliveryId = DB::table('notification_deliveries')->insertOrIgnore([
            'user_notification_id' => $notification->id,
            'user_id' => $user->id,
            'channel' => 'email',
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $delivery = DB::table('notification_deliveries')
            ->where('user_notification_id', $notification->id)
            ->where('channel', 'email')
            ->first();

        if (! $delivery || $delivery->status === 'sent') {
            return;
        }

        DB::table('notification_deliveries')
            ->where('id', $delivery->id)
            ->update(['attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);

        Mail::to($user->email)->send(new UserNotificationMail($notification->type, $notification->message));

        DB::table('notification_deliveries')
            ->where('id', $delivery->id)
            ->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);
    }
}
