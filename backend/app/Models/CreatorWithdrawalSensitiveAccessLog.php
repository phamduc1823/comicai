<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreatorWithdrawalSensitiveAccessLog extends Model
{
    use HasFactory;

    public const ACTION_REVEAL_BANK_ACCOUNT = 'reveal_bank_account';

    public $timestamps = false;

    protected $table = 'creator_withdrawal_sensitive_access_logs';

    protected $fillable = [
        'withdrawal_request_id',
        'actor_id',
        'actor_role',
        'action',
        'reason',
        'ip_address',
        'user_agent',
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
     * Enforce append-only audit log immutability.
     */
    protected static function booted(): void
    {
        static::updating(function () {
            throw new \LogicException('Nhật ký truy cập dữ liệu nhạy cảm là bất biến (append-only) và không thể chỉnh sửa.');
        });

        static::deleting(function () {
            throw new \LogicException('Nhật ký truy cập dữ liệu nhạy cảm là bất biến (append-only) và không thể xóa.');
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
