<?php

namespace App\Services;

use App\Models\AuditEvent;

class FinancialAuditRecorder
{
    private const SAFE_FIELDS = [
        'amount', 'category', 'category_id', 'title', 'description', 'label', 'name', 'source', 'transaction_date', 'contribution_date',
        'repayment_date', 'wallet_id', 'from_wallet_id', 'to_wallet_id',
        'transfer_date', 'currency', 'base_currency', 'original_currency', 'goal_id', 'debt_id',
        'budget_month', 'limit_amount', 'is_default', 'opening_balance', 'type',
        'due_date', 'status', 'target_amount', 'current_amount', 'frequency',
        'next_due', 'active',
    ];

    /**
     * Record field names and identifiers only. Never pass financial values or request payloads.
     *
     * @param  array<int, string>  $changedFields
     * @param  array<string, int|string>  $metadata
     */
    public function record(
        int $userId,
        string $action,
        string $subjectType,
        string $subjectId,
        array $changedFields,
        ?int $actorId = null,
        array $metadata = [],
    ): void {
        AuditEvent::query()->create([
            'user_id' => $userId,
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'changed_fields' => array_values(array_intersect(self::SAFE_FIELDS, array_unique($changedFields))),
            'metadata' => $metadata,
            'request_id' => app()->bound('request') ? request()->attributes->get('request_id') : null,
        ]);
    }

    public function recordBulkDeletion(
        int $userId,
        string $subjectType,
        string $scope,
        int $recordCount,
        ?int $actorId = null,
        array $changedFields = [],
    ): void {
        if ($recordCount < 1) {
            return;
        }

        $this->record(
            $userId,
            'bulk_deleted',
            $subjectType,
            $scope,
            $changedFields,
            $actorId,
            ['record_count' => $recordCount],
        );
    }
}
