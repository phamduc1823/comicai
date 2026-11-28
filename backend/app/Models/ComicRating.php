<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ComicRating extends Model
{
    use HasFactory;

    protected $table = 'comic_ratings';

    protected $fillable = [
        'comic_id',
        'user_id',
        'rating',
    ];

    protected function casts(): array
    {
        return [
            'comic_id' => 'integer',
            'user_id' => 'integer',
            'rating' => 'integer',
        ];
    }

    /**
     * The comic being rated.
     */
    public function comic(): BelongsTo
    {
        return $this->belongsTo(Comic::class, 'comic_id');
    }

    /**
     * The user who submitted this rating.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
