<?php

namespace App\Notifications;

use App\Models\CoinPaymentOrder;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class CoinPaymentSubmittedNotification extends Notification
{
    public const KIND = 'coin_payment_submitted';

    public function __construct(
        public readonly CoinPaymentOrder $order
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
     * Deduplication key to prevent duplicate notifications per order state.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->order->id;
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
        $user = $this->order->user;
        $userName = $user?->name ?? 'Người dùng';
        $formattedAmount = number_format($this->order->payment_amount, 0, ',', '.') . ' VNĐ';
        $formattedCoins = number_format($this->order->coin_amount, 0, ',', '.') . ' Coin';

        $avatarUrl = $user?->avatar_path
            ? Storage::disk('public')->url($user->avatar_path)
            : null;

        $title = 'Đơn nạp Coin mới đang được xử lý';
        $body = "Người dùng {$userName} vừa gửi yêu cầu xác nhận đơn nạp Coin #{$this->order->order_code} ({$formattedCoins} - {$formattedAmount}).";

        return [
            'kind' => self::KIND,
            'title' => $title,
            'body' => $body,
            'actor' => [
                'id' => (int) $this->order->user_id,
                'name' => (string) $userName,
                'avatar_path' => $user?->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) ($user?->role ?? 'reader'),
            ],
            'target' => [
                'type' => 'coin_payment_moderation',
                'id' => (int) $this->order->id,
                'order_code' => (string) $this->order->order_code,
                'url' => '/admin/coin-orders',
            ],
            'meta' => [
                'order_id' => (int) $this->order->id,
                'order_code' => (string) $this->order->order_code,
                'user_name' => (string) $userName,
                'payment_amount' => (int) $this->order->payment_amount,
                'coin_amount' => (int) $this->order->coin_amount,
                'transfer_content' => (string) $this->order->transfer_content,
                'submitted_at' => now()->toISOString(),
            ],
        ];
    }
}
