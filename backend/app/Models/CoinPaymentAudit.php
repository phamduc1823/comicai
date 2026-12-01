<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoinPaymentAudit extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'coin_payment_audits';

    protected $fillable = [
        'payment_order_id',
        'admin_id',
        'action',
        'old_status',
        'new_status',
        'reason',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(CoinPaymentOrder::class, 'payment_order_id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
