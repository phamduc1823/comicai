<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreatorDebtLedger extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'creator_debt_ledgers';

    protected $fillable = [
        'creator_id',
        'refund_id',
        'type',
        'amount',
        'debt_before',
        'debt_after',
        'reference_type',
        'reference_id',
        'description',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'debt_before' => 'integer',
            'debt_after' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(ComicRefund::class, 'refund_id');
    }
}
