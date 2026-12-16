<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\User;

class AccountSecurityAuditService
{
    private const ALLOWED_FIELDS = ['password', 'is_active', 'base_currency'];

    /**
     * Record account-security activity without persisting credentials or request data.
     *
     * @param  array<int, string>  $changedFields
     */
    public function record(User $user, string $action, array $changedFields = []): void
    {
        $request = app()->bound('request') ? request() : null;

        AuditEvent::query()->create([
            'user_id' => $user->getKey(),
            'actor_id' => $user->getKey(),
            'action' => $action,
            'subject_type' => 'Account',
            'subject_id' => (string) $user->getKey(),
            'changed_fields' => array_values(array_intersect(self::ALLOWED_FIELDS, array_unique($changedFields))),
            'request_id' => $request?->attributes->get('request_id'),
        ]);
    }
}
