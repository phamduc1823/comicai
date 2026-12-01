<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreatorWithdrawalStatusHistory extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'creator_withdrawal_status_histories';

    protected $fillable = [
        'withdrawal_request_id',
        'old_status',
        'new_status',
        'actor_id',
        'actor_role',
        'reason',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'withdrawal_request_id' => 'integer',
            'actor_id' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Enforce append-only audit trail immutability.
     */
    protected static function booted(): void
    {
        static::updating(function () {
            throw new \LogicException('Lịch sử trạng thái rút tiền là bất biến (append-only) và không thể chỉnh sửa.');
        });

        static::deleting(function () {
            throw new \LogicException('Lịch sử trạng thái rút tiền là bất biến (append-only) và không thể xóa.');
        });
    }

    public function withdrawalRequest(): BelongsTo
    {
        return $this->belongsTo(CreatorWithdrawalRequest::class, 'withdrawal_request_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
