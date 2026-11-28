<?php

namespace App\Notifications;

use App\Models\Comic;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class ComicSubmittedForReviewNotification extends Notification
{
    public const KIND = 'comic_submitted_for_review';

    public function __construct(
        public readonly Comic $comic,
        public readonly User $creator,
        public readonly int $chaptersCount = 0,
        public readonly ?string $batchKey = null,
        public readonly bool $isResubmission = false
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
     * Deduplication key to prevent duplicate notifications on retry or rapid clicks.
     */
    public function dedupeKey(): string
    {
        $batch = $this->batchKey ?? ($this->comic->updated_at?->timestamp ?? time());
        return self::KIND . ':' . $this->comic->id . ':c' . $this->chaptersCount . ':b' . $batch . ($this->isResubmission ? ':resubmit' : '');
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

        $title = $this->isResubmission
            ? 'Yêu cầu duyệt lại bộ truyện'
            : 'Yêu cầu kiểm duyệt truyện';

        if ($this->isResubmission) {
            $body = $this->chaptersCount > 0
                ? "Tác giả \"{$this->creator->name}\" vừa gửi duyệt lại bộ truyện \"{$this->comic->title}\" cùng {$this->chaptersCount} chương."
                : "Tác giả \"{$this->creator->name}\" vừa gửi duyệt lại bộ truyện \"{$this->comic->title}\".";
        } else {
            $body = $this->chaptersCount > 0
                ? "Truyện \"{$this->comic->title}\" có {$this->chaptersCount} chương cần duyệt"
                : "Truyện \"{$this->comic->title}\" cần được duyệt";
        }

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'actor' => [
                'id' => (int) $this->creator->id,
                'name' => (string) $this->creator->name,
                'avatar_path' => $this->creator->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->creator->role,
            ],
            'target' => [
                'type' => 'comic_moderation',
                'id' => (int) $this->comic->id,
                'url' => '/admin/moderation/comics?type=new',
            ],
            'meta' => [
                'comic_id' => (int) $this->comic->id,
                'comic_title' => $this->comic->title,
                'chapters_count' => $this->chaptersCount,
                'is_resubmission' => $this->isResubmission,
            ],
        ];
    }
}
