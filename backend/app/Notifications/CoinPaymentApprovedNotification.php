<?php

namespace App\Notifications;

use App\Models\CoinPaymentOrder;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class CoinPaymentApprovedNotification extends Notification
{
    public const KIND = 'coin_payment_approved';

    public function __construct(
        public readonly CoinPaymentOrder $order,
        public readonly ?User $admin = null
    ) {}

    /**
     * Delivery channels: database.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Deduplication key strictly unique per approved payment order.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->order->id;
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

        $formattedAmount = number_format($this->order->payment_amount, 0, ',', '.') . ' VNĐ';
        $formattedCoins = '+' . number_format($this->order->coin_amount, 0, ',', '.') . ' Coin';

        $title = 'Nạp Coin thành công';
        $body = "Giao dịch {$this->order->order_code} đã được xác nhận thành công. Số tiền: {$formattedAmount}. Coin được cộng: {$formattedCoins}. Coin đã được cộng vào ví của bạn.";

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'actor' => [
                'id' => $this->admin ? (int) $this->admin->id : null,
                'name' => $this->admin ? (string) $this->admin->name : 'Hệ Thống BlueToon',
                'avatar_path' => $this->admin?->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => 'admin',
            ],
            'target' => [
                'type' => 'wallet',
                'id' => (int) $this->order->id,
                'url' => '/wallet',
            ],
            'meta' => [
                'order_id' => (int) $this->order->id,
                'order_code' => (string) $this->order->order_code,
                'payment_amount' => (int) $this->order->payment_amount,
                'coin_amount' => (int) $this->order->coin_amount,
                'confirmed_at' => $this->order->paid_at?->toISOString() ?? now()->toISOString(),
            ],
        ];
    }
}
