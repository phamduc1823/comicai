<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ComicRefund extends Model
{
    use HasFactory;

    protected $table = 'comic_refunds';

    protected $fillable = [
        'purchase_id',
        'comic_id',
        'reader_id',
        'creator_id',
        'admin_id',
        'gross_refund_amount',
        'creator_reversal_amount',
        'creator_clawback_amount',
        'creator_debt_created',
        'platform_reversal_amount',
        'reason',
        'status',
        'idempotency_key',
        'reader_transaction_id',
        'creator_transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'gross_refund_amount' => 'integer',
            'creator_reversal_amount' => 'integer',
            'creator_clawback_amount' => 'integer',
            'creator_debt_created' => 'integer',
            'platform_reversal_amount' => 'integer',
        ];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(ComicPurchase::class, 'purchase_id');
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

    public function readerTransaction(): BelongsTo
    {
        return $this->belongsTo(CoinTransaction::class, 'reader_transaction_id');
    }

    public function creatorTransaction(): BelongsTo
    {
        return $this->belongsTo(CoinTransaction::class, 'creator_transaction_id');
    }

    public function debtLedgers(): HasMany
    {
        return $this->hasMany(CreatorDebtLedger::class, 'refund_id');
    }

    public function platformRevenueLedger(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PlatformRevenueLedger::class, 'refund_id');
    }
}
