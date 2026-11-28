<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class UserFollowedNotification extends Notification
{
    public const KIND = 'user_followed';

    public function __construct(
        public readonly User $targetUser,
        public readonly User $follower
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
     * Deduplication key strictly unique per follower-target pair within the day.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->targetUser->id . ':' . $this->follower->id . ':' . date('Y-m-d');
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
        $avatarUrl = $this->follower->avatar_path
            ? Storage::disk('public')->url($this->follower->avatar_path)
            : null;

        return [
            'kind' => self::KIND,
            'title' => 'Có người theo dõi mới',
            'body' => "{$this->follower->name} đã bắt đầu theo dõi bạn.",
            'actor' => [
                'id' => (int) $this->follower->id,
                'name' => (string) $this->follower->name,
                'avatar_path' => $this->follower->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->follower->role,
            ],
            'target' => [
                'type' => 'user_profile',
                'id' => (int) $this->follower->id,
                'url' => "/users/{$this->follower->id}",
            ],
        ];
    }
}
