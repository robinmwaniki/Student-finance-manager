<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletTransfer extends Model
{
    protected static function booted(): void
    {
        static::saving(function (WalletTransfer $transfer): void {
            if (! $transfer->from_wallet_id || ! $transfer->to_wallet_id
                || (int) $transfer->from_wallet_id === (int) $transfer->to_wallet_id) {
                throw new DomainException('A wallet transfer requires two distinct wallets.');
            }

            $wallets = Wallet::query()
                ->whereIn('id', [$transfer->from_wallet_id, $transfer->to_wallet_id])
                ->get()
                ->keyBy('id');

            $from = $wallets->get((int) $transfer->from_wallet_id);
            $to = $wallets->get((int) $transfer->to_wallet_id);

            if (! $from || ! $to
                || (int) $from->user_id !== (int) $transfer->user_id
                || (int) $to->user_id !== (int) $transfer->user_id) {
                throw new DomainException('Both wallets in a transfer must belong to the transfer owner.');
            }

            if ($from->currency !== $to->currency) {
                throw new DomainException('Wallet transfers require matching wallet currencies.');
            }
        });
    }

    protected $fillable = [
        'user_id',
        'from_wallet_id',
        'to_wallet_id',
        'amount',
        'transfer_date',
        'note',
        'submission_token',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'transfer_date' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function fromWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'from_wallet_id');
    }

    public function toWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'to_wallet_id');
    }
}
