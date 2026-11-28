<?php

namespace App\Notifications;

use App\Models\ErrorFeedback;
use Illuminate\Notifications\Notification;

class ErrorFeedbackSubmittedNotification extends Notification
{
    public const KIND = 'error_feedback_submitted';

    public function __construct(
        public readonly ErrorFeedback $feedback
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
     * Deduplication key strictly unique per error feedback record.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->feedback->id;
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
        $shortDesc = mb_substr((string) $this->feedback->description, 0, 100);
        $body = "Mã lỗi {$this->feedback->error_code} tại URL {$this->feedback->url}: \"{$shortDesc}...\"";

        return [
            'kind' => self::KIND,
            'title' => 'Phản hồi báo lỗi hệ thống',
            'body' => $body,
            'actor' => null,
            'target' => [
                'type' => 'error_feedback',
                'id' => (int) $this->feedback->id,
                'url' => '/admin/dashboard',
            ],
            'meta' => [
                'feedback_id' => (int) $this->feedback->id,
                'error_code' => (string) $this->feedback->error_code,
                'url' => (string) $this->feedback->url,
                'user_id' => $this->feedback->user_id ? (int) $this->feedback->user_id : null,
            ],
        ];
    }
}
