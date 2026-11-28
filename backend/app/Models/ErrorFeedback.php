<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ErrorFeedback extends Model
{
    use HasFactory;

    protected $table = 'error_feedbacks';

    protected $fillable = [
        'user_id',
        'error_code',
        'error_reference',
        'url',
        'description',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
