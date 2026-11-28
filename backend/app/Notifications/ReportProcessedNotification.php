<?php

namespace App\Notifications;

use App\Models\Report;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class ReportProcessedNotification extends Notification
{
    public const KIND = 'report_processed';

    public function __construct(
        public readonly Report $report,
        public readonly User $admin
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
     * Deduplication key strictly unique per report processing action.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->report->id . ':' . $this->report->status;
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

        $targetTypeText = match ($this->report->reportable_type) {
            'post' => 'bài viết cộng đồng',
            'comment' => 'bình luận',
            'comic' => 'bộ truyện',
            'chapter' => 'chương truyện',
            'user' => 'người dùng',
            default => 'nội dung',
        };

        if ($this->report->status === 'resolved') {
            $title = 'Báo cáo vi phạm đã được xử lý';
            $body = "Báo cáo của bạn về {$targetTypeText} đã được xem xét và xử lý. Cảm ơn bạn đã hỗ trợ xây dựng cộng đồng an toàn!";
        } else {
            $title = 'Báo cáo vi phạm đã được xem xét';
            $body = "Báo cáo của bạn về {$targetTypeText} đã được xem xét nhưng chưa đủ cơ sở để thực hiện biện pháp xử lý.";
        }

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'status' => (string) $this->report->status,
            'report_id' => (int) $this->report->id,
            'reportable_type' => (string) $this->report->reportable_type,
            'reportable_id' => (int) $this->report->reportable_id,
            'actor' => [
                'id' => (int) $this->admin->id,
                'name' => (string) $this->admin->name,
                'avatar_path' => $this->admin->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->admin->role,
            ],
            'target' => [
                'type' => 'report_result',
                'id' => (int) $this->report->id,
                'url' => '/community',
            ],
        ];
    }
}
