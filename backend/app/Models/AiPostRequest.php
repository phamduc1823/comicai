<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiPostRequest extends Model
{
    public const PROCESSING = 'processing';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const FREE = 'free';

    public const PAID = 'paid';

    protected $guarded = ['id'];

    protected $hidden = ['result', 'payload_hash'];

    protected function casts(): array
    {
        return [
            'free_slot' => 'integer',
            'coin_cost' => 'integer',
            'attempt' => 'integer',
            'result' => 'encrypted:array',
            'result_expires_at' => 'datetime',
        ];
    }
}
