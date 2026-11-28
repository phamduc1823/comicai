<?php

namespace App\Notifications;

use App\Models\Chapter;
use App\Models\Comic;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class ChapterSubmittedForReviewNotification extends Notification
{
    public const KIND = 'chapter_submitted_for_review';

    public function __construct(
        public readonly Comic $comic,
        public readonly User $creator,
        public readonly ?Chapter $chapter = null,
        public readonly int $chaptersCount = 1,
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
     * Deduplication key to prevent duplicate notifications per batch or single chapter submission.
     */
    public function dedupeKey(): string
    {
        if ($this->chapter !== null) {
            $stamp = $this->chapter->updated_at?->timestamp ?? time();
            return self::KIND . ':' . $this->comic->id . ':ch' . $this->chapter->id . ':t' . $stamp . ($this->isResubmission ? ':resubmit' : '');
        }

        $batch = $this->batchKey ?? (string) time();
        return self::KIND . ':' . $this->comic->id . ':bulk:' . $batch . ($this->isResubmission ? ':resubmit' : '');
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

        if ($this->chapter !== null) {
            $chapNum = rtrim(rtrim((string) $this->chapter->chapter_number, '0'), '.');
            if ($this->isResubmission) {
                $title = 'Chương truyện gửi duyệt lại';
                $body = "Tác giả \"{$this->creator->name}\" vừa gửi duyệt lại Chương #{$chapNum} của truyện \"{$this->comic->title}\".";
            } else {
                $title = 'Chương truyện mới cần duyệt';
                $body = "Chương #{$chapNum} của truyện \"{$this->comic->title}\" vừa được tác giả gửi duyệt.";
            }
        } else {
            $title = $this->isResubmission ? 'Danh sách chương gửi duyệt lại' : 'Chương truyện mới cần duyệt';
            $body = $this->isResubmission
                ? "Tác giả \"{$this->creator->name}\" vừa gửi duyệt lại {$this->chaptersCount} chương cho bộ truyện \"{$this->comic->title}\"."
                : "Tác giả \"{$this->creator->name}\" vừa gửi duyệt {$this->chaptersCount} chương cho bộ truyện \"{$this->comic->title}\".";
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
                'type' => 'chapter_moderation',
                'id' => $this->chapter ? (int) $this->chapter->id : (int) $this->comic->id,
                'url' => '/admin/moderation/chapters',
            ],
            'meta' => [
                'comic_id' => (int) $this->comic->id,
                'comic_title' => (string) $this->comic->title,
                'chapter_id' => $this->chapter ? (int) $this->chapter->id : null,
                'chapter_number' => $this->chapter ? (string) $this->chapter->chapter_number : null,
                'chapters_count' => $this->chaptersCount,
                'is_resubmission' => $this->isResubmission,
            ],
        ];
    }
}
