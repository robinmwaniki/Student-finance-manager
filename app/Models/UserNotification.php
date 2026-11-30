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
            $user = $notification->user;\n            $category = match ($notification->type) {\n                'bill_reminder' => 'bill_reminders',\n                'budget_threshold' => 'budget_alerts',\n                'recurring_transaction' => 'recurring_processing',\n                'account_security', 'security' => 'account_security',\n                default => null,\n            };\n\n            if ($user && $user->is_active && $user->email_verified_at && $category\n                && data_get($user->notification_preferences, 'email.'.$category, false)) {\n                DeliverUserNotificationEmail::dispatch($notification->id);\n            }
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
