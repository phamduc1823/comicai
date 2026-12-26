<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class WalletRefundNotification extends Notification
{
    public const KIND = 'wallet_refund';

    public function __construct(
        public readonly User $recipient,
        public readonly int $refundAmount,
        public readonly string $reason,
        public readonly int $refundTxId,
        public readonly ?int $chapterId = null,
        public readonly ?User $admin = null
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
     * Deduplication key strictly unique per refund transaction.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->refundTxId;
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
        $avatarUrl = $this->admin?->avatar_path
            ? Storage::disk('public')->url($this->admin->avatar_path)
            : null;

        $title = 'Hoàn tiền Coin thành công';
        $body = "Bạn đã được hoàn lại {$this->refundAmount} Coin. Quyền đọc chương VIP liên quan đã được thu hồi. Lý do: {$this->reason}.";

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'refund_amount' => (int) $this->refundAmount,
            'refund_transaction_id' => (int) $this->refundTxId,
            'chapter_id' => $this->chapterId ? (int) $this->chapterId : null,
            'reason' => (string) $this->reason,
            'actor' => [
                'id' => $this->admin ? (int) $this->admin->id : null,
                'name' => $this->admin ? (string) $this->admin->name : 'Hệ Thống BlueToon',
                'avatar_path' => $this->admin?->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => 'admin',
            ],
            'target' => [
                'type' => 'wallet',
                'id' => (int) $this->refundTxId,
                'url' => '/wallet',
            ],
        ];
    }
}
