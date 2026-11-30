<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionTag extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'normalized_name',
        'archived_at',
    ];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'lock_version' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
