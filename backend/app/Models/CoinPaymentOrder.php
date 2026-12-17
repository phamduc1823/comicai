<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CoinPaymentOrder extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_AWAITING_VERIFICATION = 'awaiting_verification';
    public const STATUS_PAID = 'paid';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_AWAITING_VERIFICATION,
        self::STATUS_PAID,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
        self::STATUS_REJECTED,
    ];

    protected $table = 'coin_payment_orders';

    protected $fillable = [
        'user_id',
        'order_code',
        'package_id',
        'coin_amount',
        'payment_amount',
        'bank_code',
        'bank_bin',
        'bank_account_number',
        'bank_account_name',
        'transfer_content',
        'status',
        'qr_url',
        'policy_version',
        'policy_accepted_at',
        'expires_at',
        'paid_at',
        'verified_by',
        'bank_reference',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'coin_amount' => 'integer',
            'payment_amount' => 'integer',
            'policy_accepted_at' => 'datetime',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(CoinPaymentAudit::class, 'payment_order_id')->orderBy('created_at', 'asc');
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    /**
     * Đơn chưa báo chuyển khoản và đã quá thời hạn. Đơn chờ xác minh không tự hết hạn vì người dùng có thể đã chuyển tiền.
     */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING)->where('expires_at', '<', now());
    }

    public function isExpired(): bool
    {
        if ($this->status === self::STATUS_EXPIRED) {
            return true;
        }

        if ($this->status !== self::STATUS_PENDING) {
            return false;
        }

        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function canBeCancelled(): bool
    {
        if ($this->isExpired()) {
            return false;
        }

        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_AWAITING_VERIFICATION], true);
    }

    public function canBeConfirmed(): bool
    {
        if ($this->isExpired() || $this->status === self::STATUS_EXPIRED) {
            return false;
        }

        return in_array($this->status, [
            self::STATUS_PENDING,
            self::STATUS_AWAITING_VERIFICATION,
        ], true);
    }

    public function canBeRejected(): bool
    {
        if ($this->isExpired() || $this->status === self::STATUS_EXPIRED) {
            return false;
        }

        return in_array($this->status, [
            self::STATUS_PENDING,
            self::STATUS_AWAITING_VERIFICATION,
        ], true);
    }
}
