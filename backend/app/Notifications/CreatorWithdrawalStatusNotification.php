<?php

namespace App\Notifications;

use App\Models\CreatorWithdrawalRequest;
use Illuminate\Notifications\Notification;

class CreatorWithdrawalStatusNotification extends Notification
{
    public const KIND_PROCESSING = 'withdrawal_processing';

    public const KIND_REJECTED = 'withdrawal_rejected';

    public const KIND_PAID = 'withdrawal_paid';

    public const KIND_FAILED = 'withdrawal_failed';

    public function __construct(
        public readonly CreatorWithdrawalRequest $withdrawal,
        public readonly string $kind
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
     * Deduplication key unique per withdrawal request & terminal/lifecycle transition.
     */
    public function dedupeKey(): string
    {
        return $this->kind . ':' . $this->withdrawal->id;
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
     * Build normalized notification payload for Creator Bell & API.
     * Never exposes admin identity details, bank account numbers, encrypted blobs, or QR storage paths.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $formattedVnd = number_format((int) $this->withdrawal->amount_vnd, 0, ',', '.') . ' VNĐ';
        $code = (string) $this->withdrawal->withdrawal_code;

        [$title, $body] = match ($this->kind) {
            self::KIND_PROCESSING => [
                'Yêu cầu rút tiền đang được xử lý',
                "Yêu cầu rút {$formattedVnd} (#{$code}) đang được quản trị viên tiếp nhận và xử lý chuyển khoản.",
            ],
            self::KIND_PAID => [
                'Rút tiền thành công',
                "Yêu cầu rút {$formattedVnd} (#{$code}) đã được chuyển khoản thành công.",
            ],
            self::KIND_REJECTED => [
                'Yêu cầu rút tiền bị từ chối',
                "Yêu cầu rút {$formattedVnd} (#{$code}) đã bị từ chối. Số Coin đã được hoàn lại vào ví của bạn.",
            ],
            self::KIND_FAILED => [
                'Chuyển khoản rút tiền thất bại',
                "Giao dịch chuyển khoản cho yêu cầu #{$code} ({$formattedVnd}) không thành công. Số Coin đã được hoàn lại vào ví của bạn.",
            ],
            default => [
                'Cập nhật yêu cầu rút tiền',
                "Trạng thái yêu cầu rút tiền #{$code} ({$formattedVnd}) đã được cập nhật.",
            ],
        };

        return [
            'kind' => $this->kind,
            'title' => $title,
            'body' => $body,
            'actor' => [
                'id' => null,
                'name' => 'Hệ thống BlueToon',
                'avatar_path' => null,
                'avatar_url' => null,
                'role' => 'system',
            ],
            'target' => [
                'type' => 'creator_withdrawal',
                'id' => (int) $this->withdrawal->id,
                'withdrawal_code' => $code,
                'url' => "/creator/withdrawals/{$this->withdrawal->id}",
            ],
            'meta' => [
                'withdrawal_id' => (int) $this->withdrawal->id,
                'withdrawal_code' => $code,
                'creator_id' => (int) $this->withdrawal->user_id,
                'amount_vnd' => (int) $this->withdrawal->amount_vnd,
                'amount_coin' => (int) $this->withdrawal->amount_coin,
                'status' => (string) $this->withdrawal->status,
            ],
        ];
    }
}
