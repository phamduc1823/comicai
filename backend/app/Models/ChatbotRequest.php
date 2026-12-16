<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChatbotRequest extends Model
{
    public const PROCESSING = 'processing';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const FREE = 'free';

    public const PAID = 'paid';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'free_slot' => 'integer',
            'coin_cost' => 'integer',
            'attempt' => 'integer',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatbotMessage::class);
    }
}
