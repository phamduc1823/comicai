<?php

namespace App\Notifications;

use App\Models\Comic;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class CreatorRevenueReceivedNotification extends Notification
{
    public const KIND = 'creator_revenue_received';

    public function __construct(
        public readonly Comic $comic,
        public readonly int $creatorAmount,
        public readonly int $grossPrice,
        public readonly ?int $transactionId = null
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
     * Deduplication key to prevent duplicates on retries.
     */
    public function dedupeKey(): string
    {
        return self::KIND . ':' . $this->comic->id . ':' . ($this->transactionId ?? time());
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
        $coverUrl = $this->comic->cover_path
            ? Storage::disk('public')->url($this->comic->cover_path)
            : null;

        $title = 'Doanh thu mới từ truyện VIP!';
        $body = "Độc giả đã mua trọn bộ truyện \"{$this->comic->title}\". Bạn nhận được +{$this->creatorAmount} Coin doanh thu.";

        return [
            'kind' => self::KIND,
            'type' => self::KIND,
            'title' => $title,
            'body' => $body,
            'message' => $body,
            'action_url' => '/wallet',
            'target_url' => '/wallet',
            'comic_id' => $this->comic->id,
            'comic_title' => $this->comic->title,
            'amount' => $this->creatorAmount,
            'gross_price' => $this->grossPrice,
            'transaction_id' => $this->transactionId,
            'cover_url' => $coverUrl,
            'actor' => [
                'name' => 'Hệ thống BlueToon',
                'avatar_url' => null,
                'role' => 'system',
            ],
            'created_at' => now()->toISOString(),
        ];
    }
}
