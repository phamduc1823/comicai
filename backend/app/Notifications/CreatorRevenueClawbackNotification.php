<?php

namespace App\Notifications;

use App\Models\Comic;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class CreatorRevenueClawbackNotification extends Notification
{
    public const KIND = 'creator_revenue_clawback';

    public function __construct(
        public readonly User $creator,
        public readonly Comic $comic,
        public readonly int $clawbackAmount,
        public readonly int $debtCreated,
        public readonly string $reason,
        public readonly int $refundId,
        public readonly ?User $admin = null
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->comic->id . ':' . $this->refundId;
    }

    public function toDatabase(object $notifiable): array
    {
        return $this->toPayload();
    }

    public function toPayload(): array
    {
        $avatarUrl = $this->admin?->avatar_path
            ? Storage::disk('public')->url($this->admin->avatar_path)
            : null;

        $title = 'Thu hồi doanh thu truyện VIP';
        if ($this->debtCreated > 0) {
            $body = "Giao dịch mua truyện \"{$this->comic->title}\" đã được hoàn tiền cho độc giả. Hệ thống đã thu hồi {$this->clawbackAmount} Coin từ ví và ghi nhận {$this->debtCreated} Coin nợ cần bù trừ từ doanh thu tương lai. Lý do: {$this->reason}.";
        } else {
            $body = "Giao dịch mua truyện \"{$this->comic->title}\" đã được hoàn tiền cho độc giả. Hệ thống đã thu hồi {$this->clawbackAmount} Coin từ ví của bạn. Lý do: {$this->reason}.";
        }

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'comic_id' => (int) $this->comic->id,
            'comic_title' => (string) $this->comic->title,
            'clawback_amount' => (int) $this->clawbackAmount,
            'debt_created' => (int) $this->debtCreated,
            'refund_id' => (int) $this->refundId,
            'reason' => (string) $this->reason,
            'actor' => [
                'id' => $this->admin ? (int) $this->admin->id : null,
                'name' => $this->admin ? (string) $this->admin->name : 'Quản trị viên',
                'avatar_path' => $this->admin?->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => 'admin',
            ],
            'target' => [
                'type' => 'wallet',
                'id' => (int) $this->refundId,
                'url' => '/wallet',
            ],
        ];
    }
}
