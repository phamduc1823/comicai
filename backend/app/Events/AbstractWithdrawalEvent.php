<?php

namespace App\Events;

use App\Models\CreatorWithdrawalRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

abstract class AbstractWithdrawalEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public readonly int $withdrawalId;

    public readonly string $withdrawalCode;

    public readonly int $creatorId;

    public readonly int $amountVnd;

    public readonly int $amountCoin;

    public readonly string $status;

    public readonly ?string $createdAt;

    public readonly string $occurredAt;

    public function __construct(CreatorWithdrawalRequest $withdrawal, ?string $occurredAt = null)
    {
        $this->withdrawalId = (int) $withdrawal->id;
        $this->withdrawalCode = (string) $withdrawal->withdrawal_code;
        $this->creatorId = (int) $withdrawal->user_id;
        $this->amountVnd = (int) $withdrawal->amount_vnd;
        $this->amountCoin = (int) $withdrawal->amount_coin;
        $this->status = (string) $withdrawal->status;
        $this->createdAt = $withdrawal->created_at?->toISOString();
        $this->occurredAt = $occurredAt ?? now()->toISOString();
    }

    /**
     * Broadcast exclusively to the owning creator's private channel and the active admin withdrawal channel.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('users.' . $this->creatorId),
            new PrivateChannel('admin.withdrawals'),
        ];
    }

    /**
     * Strictly whitelist minimal, non-sensitive withdrawal fields.
     * Never exposes account numbers, encrypted blobs, QR paths, or internal metadata.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'withdrawal_id' => $this->withdrawalId,
            'withdrawal_code' => $this->withdrawalCode,
            'creator_id' => $this->creatorId,
            'amount_vnd' => $this->amountVnd,
            'amount_coin' => $this->amountCoin,
            'status' => $this->status,
            'created_at' => $this->createdAt,
            'occurred_at' => $this->occurredAt,
        ];
    }

    abstract public function broadcastAs(): string;
}
