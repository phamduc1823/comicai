<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreatorWithdrawableLedger extends Model
{
    use HasFactory;

    public const TYPE_BACKFILL_INITIAL = 'backfill_initial';
    public const TYPE_EARNING_CREDIT = 'earning_credit';
    public const TYPE_SPENDING_DEBIT = 'spending_debit';
    public const TYPE_CLAWBACK_DEBIT = 'clawback_debit';
    public const TYPE_REFUND_RESTORE = 'refund_restore';
    public const TYPE_WITHDRAWAL_HOLD = 'withdrawal_hold';
    public const TYPE_WITHDRAWAL_REFUND = 'withdrawal_refund';
    public const TYPE_MANUAL_RECONCILIATION = 'manual_reconciliation';

    public const TYPES = [
        self::TYPE_BACKFILL_INITIAL,
        self::TYPE_EARNING_CREDIT,
        self::TYPE_SPENDING_DEBIT,
        self::TYPE_CLAWBACK_DEBIT,
        self::TYPE_REFUND_RESTORE,
        self::TYPE_WITHDRAWAL_HOLD,
        self::TYPE_WITHDRAWAL_REFUND,
        self::TYPE_MANUAL_RECONCILIATION,
    ];

    public $timestamps = false;

    protected $table = 'creator_withdrawable_ledgers';

    protected $fillable = [
        'wallet_id',
        'user_id',
        'coin_transaction_id',
        'type',
        'amount',
        'withdrawable_before',
        'withdrawable_after',
        'reference_type',
        'reference_id',
        'admin_id',
        'idempotency_key',
        'unique_marker',
        'metadata',
        'description',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'wallet_id' => 'integer',
            'user_id' => 'integer',
            'coin_transaction_id' => 'integer',
            'amount' => 'integer',
            'withdrawable_before' => 'integer',
            'withdrawable_after' => 'integer',
            'reference_id' => 'integer',
            'admin_id' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Enforce append-only immutability on the withdrawable ledger.
     */
    protected static function booted(): void
    {
        static::updating(function () {
            throw new \LogicException('Sổ cái CreatorWithdrawableLedger là bất biến (append-only) và không thể chỉnh sửa.');
        });

        static::deleting(function () {
            throw new \LogicException('Sổ cái CreatorWithdrawableLedger là bất biến (append-only) và không thể xóa.');
        });
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallet_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function coinTransaction(): BelongsTo
    {
        return $this->belongsTo(CoinTransaction::class, 'coin_transaction_id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
