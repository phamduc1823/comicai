<?php

namespace App\Events;

use App\Models\CoinPaymentOrder;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CoinPaymentApproved implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public CoinPaymentOrder $order
    ) {}

    /**
     * Broadcast to the specific recipient user's private channel.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('chat.user.' . $this->order->user_id),
        ];
    }

    /**
     * The event's broadcast name.
     */
    public function broadcastAs(): string
    {
        return 'CoinPaymentApproved';
    }

    /**
     * Whitelist payload for user top-up confirmation.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'order_id' => (int) $this->order->id,
            'order_code' => (string) $this->order->order_code,
            'payment_amount' => (int) $this->order->payment_amount,
            'coin_amount' => (int) $this->order->coin_amount,
            'confirmed_at' => $this->order->paid_at?->toISOString() ?? now()->toISOString(),
        ];
    }
}
