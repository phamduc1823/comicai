<?php

namespace App\Events;

use App\Models\CoinPaymentOrder;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CoinPaymentSubmitted implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public CoinPaymentOrder $order
    ) {}

    /**
     * Broadcast to dedicated authorized admin coin payments channel.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('admin.coin-payments'),
        ];
    }

    /**
     * The event's broadcast name.
     */
    public function broadcastAs(): string
    {
        return 'CoinPaymentSubmitted';
    }

    /**
     * Whitelist payload to protect sensitive financial details.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'order_id' => (int) $this->order->id,
            'order_code' => (string) $this->order->order_code,
            'user_id' => (int) $this->order->user_id,
            'user_name' => (string) ($this->order->user?->name ?? 'Người dùng'),
            'payment_amount' => (int) $this->order->payment_amount,
            'coin_amount' => (int) $this->order->coin_amount,
            'transfer_content' => (string) $this->order->transfer_content,
            'submitted_at' => now()->toISOString(),
        ];
    }
}
