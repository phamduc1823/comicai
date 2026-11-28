<?php

namespace App\Notifications;

use App\Models\CreatorApplication;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class CreatorApplicationSubmittedNotification extends Notification
{
    public const KIND = 'creator_application_submitted';

    public function __construct(
        public readonly CreatorApplication $application,
        public readonly User $applicant,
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
     * Deduplication key to prevent duplicate notifications per application version.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->application->id . ':v' . $this->application->version;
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
        $avatarUrl = $this->applicant->avatar_path
            ? Storage::disk('public')->url($this->applicant->avatar_path)
            : null;

        $title = $this->isResubmission
            ? 'Hồ sơ Creator nộp lại cần xét duyệt'
            : 'Hồ sơ đăng ký Creator mới cần xét duyệt';

        $body = $this->isResubmission
            ? "Độc giả \"{$this->applicant->name}\" đã nộp lại hồ sơ Creator ({$this->application->pen_name}) sau khi chỉnh sửa."
            : "Độc giả \"{$this->applicant->name}\" vừa nộp hồ sơ đăng ký làm Creator với bút danh \"{$this->application->pen_name}\".";

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'actor' => [
                'id' => (int) $this->applicant->id,
                'name' => (string) $this->applicant->name,
                'avatar_path' => $this->applicant->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->applicant->role,
            ],
            'target' => [
                'type' => 'creator_application_moderation',
                'id' => (int) $this->application->id,
                'url' => "/admin/creator-applications/{$this->application->id}",
            ],
            'meta' => [
                'application_id' => (int) $this->application->id,
                'application_code' => (string) $this->application->application_code,
                'pen_name' => (string) $this->application->pen_name,
                'version' => (int) $this->application->version,
                'is_resubmission' => $this->isResubmission,
            ],
        ];
    }
}
