<?php

namespace App\Observers;

use App\Models\AuditEvent;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class FinancialAuditObserver
{
    private const TRACKED_FIELDS = [
        'amount',
        'category',
        'category_id',
        'title',
        'description',
        'label',
        'name',
        'source',
        'transaction_date',
        'contribution_date',
        'repayment_date',
        'wallet_id',
        'from_wallet_id',
        'to_wallet_id',
        'transfer_date',
        'currency',
        'base_currency',
        'original_currency',
        'goal_id',
        'debt_id',
        'budget_month',
        'limit_amount',
        'is_default',
        'opening_balance',
        'type',
        'due_date',
        'status',
        'target_amount',
        'current_amount',
        'frequency',
        'next_due',
        'active',
    ];

    public function created(Model $model): void
    {
        // User registration provisions a default wallet automatically. It is a
        // system bootstrap record, not a user-initiated financial action.
        if ($model instanceof Wallet && $model->is_default && Auth::id() === null) {
            return;
        }

        $this->record($model, 'created', array_keys($model->getAttributes()));
    }

    public function updated(Model $model): void
    {
        $this->record($model, 'updated', array_keys($model->getChanges()));
    }

    public function deleted(Model $model): void
    {
        $this->record($model, 'deleted', []);
    }

    /**
     * Store field names only. Never persist financial values or request payloads.
     *
     * The observer runs on the same database connection and transaction as the
     * model write, so a rollback also removes its audit event.
     *
     * @param  array<int, string>  $fields
     */
    private function record(Model $model, string $action, array $fields): void
    {
        $ownerId = $model->getAttribute('user_id');

        if ($ownerId === null) {
            return;
        }

        $changedFields = array_values(array_intersect(
            self::TRACKED_FIELDS,
            array_unique($fields),
        ));

        if ($action === 'updated' && $changedFields === []) {
            return;
        }

        $request = app()->bound('request') ? request() : null;

        AuditEvent::query()->create([
            'user_id' => $ownerId,
            'actor_id' => Auth::id(),
            'action' => $action,
            'subject_type' => class_basename($model),
            'subject_id' => (string) $model->getKey(),
            'changed_fields' => $changedFields,
            'request_id' => $request?->attributes->get('request_id'),
        ]);
    }
}
