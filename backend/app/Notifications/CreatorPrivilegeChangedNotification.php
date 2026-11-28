<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class CreatorPrivilegeChangedNotification extends Notification
{
    public const KIND = 'creator_privilege_changed';

    public function __construct(
        public readonly User $targetUser,
        public readonly User $admin,
        public readonly string $action, // 'revoked' | 'reapply_granted'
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
     * Deduplication key strictly unique per action shift.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->targetUser->id . ':' . $this->action . ':' . time();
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

        if ($this->action === 'revoked') {
            $title = 'Quyền tác giả (Creator) đã bị thu hồi';
            $body = 'Quyền tác giả của bạn đã bị thu hồi.' .
                ($this->reason ? " Lý do: {$this->reason}." : '');
            $url = '/';
        } else {
            $title = 'Đã được cấp phép đăng ký lại Creator';
            $body = 'Quản trị viên đã cho phép bạn nộp lại đơn đăng ký Creator.' .
                ($this->reason ? " Ghi chú: {$this->reason}." : '');
            $url = '/become-creator';
        }

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'action' => $this->action,
            'reason' => $this->reason,
            'actor' => [
                'id' => (int) $this->admin->id,
                'name' => (string) $this->admin->name,
                'avatar_path' => $this->admin->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->admin->role,
            ],
            'target' => [
                'type' => 'creator_privilege',
                'id' => (int) $this->targetUser->id,
                'url' => $url,
            ],
        ];
    }
}
