<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreatorWithdrawalRequest extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PAID = 'paid';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_PAID,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
        self::STATUS_FAILED,
    ];

    protected $table = 'creator_withdrawal_requests';

    protected $hidden = [
        'account_number_encrypted',
    ];

    protected $fillable = [
        'withdrawal_code',
        'user_id',
        'wallet_id',
        'bank_account_id',
        'bank_name',
        'bank_code',
        'account_holder_name',
        'account_number_encrypted',
        'account_number_last4',
        'branch',
        'qr_image_path',
        'amount_vnd',
        'amount_coin',
        'exchange_rate',
        'fee_vnd',
        'net_amount_vnd',
        'status',
        'idempotency_key',
        'hold_transaction_id',
        'refund_transaction_id',
        'processed_by',
        'processed_at',
        'paid_by',
        'paid_at',
        'rejected_by',
        'rejected_at',
        'failed_by',
        'failed_at',
        'cancelled_at',
        'reason',
        'bank_transaction_reference',
        'bank_error_code',
        'failure_proof_path',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'wallet_id' => 'integer',
            'bank_account_id' => 'integer',
            'account_number_encrypted' => 'encrypted',
            'amount_vnd' => 'integer',
            'amount_coin' => 'integer',
            'exchange_rate' => 'integer',
            'fee_vnd' => 'integer',
            'net_amount_vnd' => 'integer',
            'hold_transaction_id' => 'integer',
            'refund_transaction_id' => 'integer',
            'processed_by' => 'integer',
            'paid_by' => 'integer',
            'rejected_by' => 'integer',
            'failed_by' => 'integer',
            'processed_at' => 'datetime',
            'paid_at' => 'datetime',
            'rejected_at' => 'datetime',
            'failed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function getMaskedAccountNumber(): string
    {
        return '******' . ($this->account_number_last4 ?: '****');
    }

    public function canBeCancelledByCreator(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallet_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(CreatorBankAccount::class, 'bank_account_id');
    }

    public function holdTransaction(): BelongsTo
    {
        return $this->belongsTo(CoinTransaction::class, 'hold_transaction_id');
    }

    public function refundTransaction(): BelongsTo
    {
        return $this->belongsTo(CoinTransaction::class, 'refund_transaction_id');
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function failer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'failed_by');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(CreatorWithdrawalStatusHistory::class, 'withdrawal_request_id')->orderBy('id', 'asc');
    }

    public function sensitiveAccessLogs(): HasMany
    {
        return $this->hasMany(CreatorWithdrawalSensitiveAccessLog::class, 'withdrawal_request_id')->orderBy('id', 'asc');
    }
}
