<?php

namespace App\Notifications;

use App\Models\Comic;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class ComicChangesReviewResultNotification extends Notification
{
    public const KIND = 'comic_changes_review_result';

    public function __construct(
        public readonly Comic $comic,
        public readonly User $admin,
        public readonly string $action, // 'approved' | 'rejected'
        public readonly ?string $reason = null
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
     * Deduplication key strictly unique per comic changes review action.
     */
    public function dedupeKey(): string
    {
        $timestamp = $this->comic->updated_at?->timestamp ?? time();
        return self::KIND . ':' . $this->comic->id . ':' . $this->action . ':' . $timestamp;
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
        $avatarUrl = $this->admin->avatar_path
            ? Storage::disk('public')->url($this->admin->avatar_path)
            : null;

        if ($this->action === 'approved') {
            $title = 'Bản chỉnh sửa truyện đã được duyệt';
            $body = "Bản chỉnh sửa thông tin cho bộ truyện \"{$this->comic->title}\" đã được phê duyệt và cập nhật công khai.";
        } else {
            $title = 'Bản chỉnh sửa truyện bị từ chối';
            $body = "Bản chỉnh sửa thông tin cho bộ truyện \"{$this->comic->title}\" đã bị từ chối." .
                ($this->reason ? " Lý do: {$this->reason}." : '');
        }

        $targetUrl = $this->action === 'approved'
            ? "/comics/{$this->comic->slug}"
            : "/creator/comics/{$this->comic->id}/edit";

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'action' => $this->action,
            'reason' => $this->reason,
            'comic_id' => (int) $this->comic->id,
            'comic_slug' => (string) $this->comic->slug,
            'actor' => [
                'id' => (int) $this->admin->id,
                'name' => (string) $this->admin->name,
                'avatar_path' => $this->admin->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->admin->role,
            ],
            'target' => [
                'type' => $this->action === 'approved' ? 'comic' : 'creator_comic',
                'id' => (int) $this->comic->id,
                'slug' => (string) $this->comic->slug,
                'url' => $targetUrl,
            ],
        ];
    }
}
