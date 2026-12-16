<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

class AiUsageLog extends Model
{
    public $timestamps = false;

    protected $table = 'ai_usage_logs';

    protected $fillable = [
        'request_id',
        'user_id',
        'actor_type',
        'actor_key_hash',
        'task_type',
        'prompt_version',
        'provider',
        'model',
        'reference_type',
        'reference_id',
        'coin_transaction_id',
        'prompt_tokens',
        'candidates_tokens',
        'thoughts_tokens',
        'cached_tokens',
        'total_tokens',
        'estimated_cost_usd',
        'latency_ms',
        'http_status',
        'status',
        'error_code',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'reference_id' => 'integer',
            'coin_transaction_id' => 'integer',
            'prompt_tokens' => 'integer',
            'candidates_tokens' => 'integer',
            'thoughts_tokens' => 'integer',
            'cached_tokens' => 'integer',
            'total_tokens' => 'integer',
            'estimated_cost_usd' => 'float',
            'latency_ms' => 'integer',
            'http_status' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (AiUsageLog $log) {
            if ($log->request_id !== null && (! preg_match('/^[a-zA-Z0-9._:-]{8,64}$/', (string) $log->request_id) || preg_match('/^AIza/i', (string) $log->request_id))) {
                throw new InvalidArgumentException('request_id không đúng định dạng correlation ID hợp lệ (8-64 ký tự an toàn).');
            }

            if ($log->actor_key_hash !== null && ! preg_match('/^[a-f0-9]{64}$/i', (string) $log->actor_key_hash)) {
                throw new InvalidArgumentException('actor_key_hash phải là chuỗi SHA-256 hex 64 ký tự hợp lệ.');
            }
        });

        static::updating(function () {
            throw new LogicException('Bảng nhật ký ai_usage_logs là bất biến (append-only) và không thể chỉnh sửa.');
        });

        static::deleting(function () {
            throw new LogicException('Bảng nhật ký ai_usage_logs là bất biến (append-only) và không thể xóa.');
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function coinTransaction(): BelongsTo
    {
        return $this->belongsTo(CoinTransaction::class, 'coin_transaction_id');
    }
}
