<?php

namespace App\Notifications;

use App\Models\Comic;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class ComicChangesSubmittedNotification extends Notification
{
    public const KIND = 'comic_changes_submitted';

    public function __construct(
        public readonly Comic $comic,
        public readonly User $creator,
        public readonly ?string $batchKey = null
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
     * Deduplication key to prevent duplicate notifications per change batch.
     */
    public function dedupeKey(): string
    {
        $batch = $this->batchKey ?? ($this->comic->updated_at?->timestamp ?? time());
        return self::KIND . ':' . $this->comic->id . ':b' . $batch;
    }

    /**
     * Build the database notification payload.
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
        $avatarUrl = $this->creator->avatar_path
            ? Storage::disk('public')->url($this->creator->avatar_path)
            : null;

        $body = "Tác giả \"{$this->creator->name}\" vừa gửi bản chỉnh sửa thông tin cho bộ truyện \"{$this->comic->title}\" cần duyệt.";

        return [
            'kind' => self::KIND,
            'title' => 'Bản chỉnh sửa truyện chờ duyệt',
            'body' => $body,
            'actor' => [
                'id' => (int) $this->creator->id,
                'name' => (string) $this->creator->name,
                'avatar_path' => $this->creator->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->creator->role,
            ],
            'target' => [
                'type' => 'comic_changes_moderation',
                'id' => (int) $this->comic->id,
                'url' => '/admin/moderation/comics?type=changes',
            ],
            'meta' => [
                'comic_id' => (int) $this->comic->id,
                'comic_title' => (string) $this->comic->title,
            ],
        ];
    }
}
