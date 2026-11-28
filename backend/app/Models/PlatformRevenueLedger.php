<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformRevenueLedger extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'platform_revenue_ledgers';

    protected $fillable = [
        'transaction_type',
        'amount',
        'purchase_id',
        'distribution_id',
        'refund_id',
        'comic_id',
        'reader_id',
        'creator_id',
        'admin_id',
        'status',
        'idempotency_key',
        'description',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (PlatformRevenueLedger $ledger) {
            throw new \LogicException('Giao dịch sổ cái PlatformRevenueLedger là bất biến (append-only) và không thể chỉnh sửa.');
        });

        static::deleting(function (PlatformRevenueLedger $ledger) {
            throw new \LogicException('Giao dịch sổ cái PlatformRevenueLedger là bất biến (append-only) và không thể xóa.');
        });
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(ComicPurchase::class, 'purchase_id');
    }

    public function distribution(): BelongsTo
    {
        return $this->belongsTo(ComicRevenueDistribution::class, 'distribution_id');
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(ComicRefund::class, 'refund_id');
    }

    public function comic(): BelongsTo
    {
        return $this->belongsTo(Comic::class, 'comic_id');
    }

    public function reader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reader_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
