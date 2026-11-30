<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionCategory extends Model
{
    protected $fillable = [
        'user_id',
        'type',
        'name',
        'normalized_name',
        'color',
        'icon',
        'is_default',
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'lock_version' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
