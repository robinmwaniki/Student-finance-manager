<?php

namespace App\Models;

use App\Jobs\DeliverUserNotificationEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserNotification extends Model
{
    protected static function booted(): void
    {
        static::created(function (UserNotification $notification): void {
            $user = $notification->user;
            $category = match ($notification->type) {
                'bill_reminder' => 'bill_reminders',
                'budget_threshold' => 'budget_alerts',
                'recurring_transaction' => 'recurring_processing',
                'account_security', 'security' => 'account_security',
                default => null,
            };

            if ($user && $user->is_active && $user->email_verified_at && $category
                && data_get($user->notification_preferences, 'email.'.$category, false)) {
                DeliverUserNotificationEmail::dispatch($notification->id);
            }
        });
    }

    protected $table = 'user_notifications';

    public $timestamps = false;

    protected $fillable = ['user_id', 'message', 'status', 'type', 'created_at', 'deduplication_key', 'read_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'read_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
