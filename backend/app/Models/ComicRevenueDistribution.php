<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ComicRevenueDistribution extends Model
{
    use HasFactory;

    protected $table = 'comic_revenue_distributions';

    protected $fillable = [
        'purchase_id',
        'comic_id',
        'reader_id',
        'creator_id',
        'gross_amount',
        'creator_share_rate',
        'creator_amount',
        'platform_amount',
        'creator_transaction_id',
        'status',
    ];

    protected $casts = [
        'gross_amount' => 'integer',
        'creator_share_rate' => 'integer',
        'creator_amount' => 'integer',
        'platform_amount' => 'integer',
    ];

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

    public function creatorTransaction(): BelongsTo
    {
        return $this->belongsTo(CoinTransaction::class, 'creator_transaction_id');
    }

    public function platformRevenueLedgers(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PlatformRevenueLedger::class, 'distribution_id');
    }
}
