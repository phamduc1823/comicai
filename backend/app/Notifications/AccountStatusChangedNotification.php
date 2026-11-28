<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class AccountStatusChangedNotification extends Notification
{
    public const KIND = 'account_status_changed';

    public function __construct(
        public readonly User $targetUser,
        public readonly User $admin,
        public readonly string $actionType, // 'status' | 'role'
        public readonly array $details = []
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
     * Deduplication key strictly unique per action and state shift.
     */
    public function dedupeKey(): string
    {
        $actionKey = $this->actionType === 'status'
            ? ($this->details['is_active'] ? 'active' : 'inactive')
            : ($this->details['new_role'] ?? 'unknown');

        return self::KIND . ':' . $this->targetUser->id . ':' . $this->actionType . ':' . $actionKey . ':' . time();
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

        if ($this->actionType === 'status') {
            $isActive = ! empty($this->details['is_active']);
            $title = $isActive ? 'Tài khoản đã được kích hoạt lại' : 'Tài khoản của bạn đã bị tạm khóa';
            $body = $isActive
                ? 'Tài khoản của bạn đã được quản trị viên kích hoạt lại và có thể sử dụng bình thường.'
                : 'Tài khoản của bạn đã bị quản trị viên tạm khóa. Vui lòng liên hệ ban quản trị để biết thêm chi tiết.';
        } else {
            $roleName = match ($this->details['new_role'] ?? '') {
                'admin' => 'Quản trị viên (Admin)',
                'creator' => 'Tác giả (Creator)',
                'reader' => 'Độc giả (Reader)',
                default => (string) ($this->details['new_role'] ?? 'người dùng'),
            };
            $title = 'Vai trò tài khoản đã được cập nhật';
            $body = "Vai trò tài khoản của bạn đã được quản trị viên cập nhật thành {$roleName}.";
        }

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'action_type' => $this->actionType,
            'details' => $this->details,
            'actor' => [
                'id' => (int) $this->admin->id,
                'name' => (string) $this->admin->name,
                'avatar_path' => $this->admin->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->admin->role,
            ],
            'target' => [
                'type' => 'user_profile',
                'id' => (int) $this->targetUser->id,
                'url' => '/profile',
            ],
        ];
    }
}
