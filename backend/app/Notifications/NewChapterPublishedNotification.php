<?php

namespace App\Notifications;

use App\Models\Chapter;
use App\Models\Comic;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class NewChapterPublishedNotification extends Notification
{
    public const KIND = 'new_chapter_published';

    public function __construct(
        public readonly Comic $comic,
        public readonly Chapter $chapter,
        public readonly ?User $creator = null
    ) {}

    /**
     * Delivery channels: database only.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Deduplication key strictly unique per chapter and user.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->chapter->id;
    }

    /**
     * Build database notification payload.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->toPayload();
    }

    /**
     * Build normalized notification data payload for bell & API.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $avatarUrl = $this->creator?->avatar_path
            ? Storage::disk('public')->url($this->creator->avatar_path)
            : null;

        $chapterTitle = $this->chapter->title ? " ({$this->chapter->title})" : '';

        return [
            'kind' => self::KIND,
            'title' => "Chương mới: {$this->comic->title}",
            'body' => "Chương {$this->chapter->chapter_number}{$chapterTitle} của bộ truyện \"{$this->comic->title}\" vừa được phát hành!",
            'comic_id' => (int) $this->comic->id,
            'chapter_id' => (int) $this->chapter->id,
            'chapter_number' => $this->chapter->chapter_number,
            'actor' => [
                'id' => $this->creator ? (int) $this->creator->id : null,
                'name' => $this->creator ? (string) $this->creator->name : 'Tác giả',
                'avatar_path' => $this->creator?->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => 'creator',
            ],
            'target' => [
                'type' => 'chapter',
                'id' => (int) $this->chapter->id,
                'comic_slug' => (string) $this->comic->slug,
                'chapter_number' => (float) $this->chapter->chapter_number,
                'url' => "/comics/{$this->comic->slug}/chapters/" . (float) $this->chapter->chapter_number,
            ],
        ];
    }
}
