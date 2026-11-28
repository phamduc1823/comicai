<?php

namespace App\Notifications;

use App\Models\Report;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class ContentViolationWarningNotification extends Notification
{
    public const KIND = 'content_violation_warning';

    public function __construct(
        public readonly ?Report $report = null,
        public readonly ?User $admin = null,
        public readonly ?string $entityType = null,
        public readonly ?int $entityId = null,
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
     * Deduplication key strictly unique per report violation on target entity.
     */
    public function dedupeKey(): string
    {
        $id = $this->report?->id ?? ($this->entityId ?? time());
        $type = $this->report?->reportable_type ?? ($this->entityType ?? 'content');
        $targetId = $this->report?->reportable_id ?? ($this->entityId ?? 0);
        return self::KIND . ':' . $id . ':' . $type . ':' . $targetId . ':' . time();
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
     * Strictly preserves reporter anonymity (never includes reporter id or name) and excludes internal admin notes.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $avatarUrl = $this->admin?->avatar_path
            ? Storage::disk('public')->url($this->admin->avatar_path)
            : null;

        $targetType = $this->report?->reportable_type ?? ($this->entityType ?? 'post');
        $targetId = (int) ($this->report?->reportable_id ?? ($this->entityId ?? 0));
        $reason = trim((string) ($this->report?->reason ?? ($this->reason ?? 'Vi phạm tiêu chuẩn cộng đồng')));

        $targetTypeText = match ($targetType) {
            'post' => 'Bài viết cộng đồng',
            'comment' => 'Bình luận',
            'comic' => 'Bộ truyện',
            'chapter' => 'Chương truyện',
            'user' => 'Tài khoản',
            default => 'Nội dung',
        };

        $title = 'Cảnh báo vi phạm nội dung';
        $body = "{$targetTypeText} của bạn đã bị quản trị viên xử lý do vi phạm tiêu chuẩn cộng đồng" .
            ($reason !== '' ? " (Lý do: {$reason})." : '.');

        $url = match ($targetType) {
            'comic', 'chapter' => '/creator/comics',
            'post', 'comment' => '/community',
            default => '/',
        };

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'reportable_type' => (string) $targetType,
            'reportable_id' => $targetId,
            'public_reason' => $reason,
            'actor' => [
                'id' => $this->admin ? (int) $this->admin->id : null,
                'name' => 'Ban Quản Trị',
                'avatar_path' => $this->admin?->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => 'admin',
            ],
            'target' => [
                'type' => 'content_violation',
                'id' => $targetId,
                'url' => $url,
            ],
        ];
    }
}
