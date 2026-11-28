<?php

namespace App\Notifications;

use App\Models\Report;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class ReportSubmittedNotification extends Notification
{
    public const KIND = 'report_submitted';

    public function __construct(
        public readonly Report $report,
        public readonly User $reporter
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
     * Deduplication key strictly unique per report record.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->report->id;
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
        $avatarUrl = $this->reporter->avatar_path
            ? Storage::disk('public')->url($this->reporter->avatar_path)
            : null;

        $targetTypeText = match ($this->report->reportable_type) {
            'post' => 'bài viết cộng đồng',
            'comment' => 'bình luận',
            'comic' => 'bộ truyện',
            'chapter' => 'chương truyện',
            'user' => 'người dùng',
            default => 'nội dung',
        };

        $body = "Người dùng \"{$this->reporter->name}\" vừa báo cáo vi phạm về {$targetTypeText} (Lý do: {$this->report->reason}).";

        return [
            'kind' => self::KIND,
            'title' => 'Báo cáo vi phạm mới',
            'body' => $body,
            'actor' => [
                'id' => (int) $this->reporter->id,
                'name' => (string) $this->reporter->name,
                'avatar_path' => $this->reporter->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->reporter->role,
            ],
            'target' => [
                'type' => 'report_moderation',
                'id' => (int) $this->report->id,
                'url' => '/admin/reports',
            ],
            'meta' => [
                'report_id' => (int) $this->report->id,
                'reportable_type' => (string) $this->report->reportable_type,
                'reportable_id' => (int) $this->report->reportable_id,
                'reason' => (string) $this->report->reason,
            ],
        ];
    }
}
