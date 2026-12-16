<?php

namespace App\Services\Chatbot;

use App\Models\Comic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

/**
 * Shared public-visibility rule and card shape for comics shown by the chatbot.
 */
final class ComicCard
{
    public static function visible(): Builder
    {
        return Comic::query()
            ->where('approval_status', 'approved')
            ->where('status', '!=', 'draft');
    }

    /**
     * @return array{id:int,title:string,slug:string,cover_url:?string,author_name:?string,stat:?string}
     */
    public static function make(Comic $comic, ?string $stat = null): array
    {
        return [
            'id' => (int) $comic->id,
            'title' => (string) $comic->title,
            'slug' => (string) $comic->slug,
            'cover_url' => $comic->cover_path ? Storage::disk('public')->url($comic->cover_path) : null,
            'author_name' => $comic->author_name,
            'stat' => $stat,
        ];
    }
}
