<?php

namespace App\Notifications;

use App\Models\CreatorWithdrawalRequest;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class CreatorWithdrawalSubmittedNotification extends Notification
{
    public const KIND_CREATED = 'withdrawal_created';

    public const KIND_CANCELLED = 'withdrawal_cancelled';

    public function __construct(
        public readonly CreatorWithdrawalRequest $withdrawal,
        public readonly User $creator,
        public readonly string $kind = self::KIND_CREATED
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
     * Deduplication key unique per withdrawal request & notification kind.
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
     * Build normalized notification payload (strictly whitelisted; no sensitive banking/QR details).
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $avatarUrl = $this->creator->avatar_path
            ? Storage::disk('public')->url($this->creator->avatar_path)
            : null;

        $formattedVnd = number_format((int) $this->withdrawal->amount_vnd, 0, ',', '.') . ' VNĐ';
        $code = (string) $this->withdrawal->withdrawal_code;

        if ($this->kind === self::KIND_CANCELLED) {
            $title = 'Creator đã hủy yêu cầu rút tiền';
            $body = "{$this->creator->name} đã hủy yêu cầu rút tiền #{$code} ({$formattedVnd}).";
        } else {
            $title = 'Yêu cầu rút tiền mới cần xử lý';
            $body = "{$this->creator->name} vừa gửi yêu cầu rút {$formattedVnd} (#{$code}).";
        }

        return [
            'kind' => $this->kind,
            'title' => $title,
            'body' => $body,
            'actor' => [
                'id' => (int) $this->creator->id,
                'name' => (string) $this->creator->name,
                'avatar_path' => $this->creator->avatar_path,
                'avatar_url' => $avatarUrl,
                'role' => (string) $this->creator->role,
            ],
            'target' => [
                'type' => 'admin_withdrawal',
                'id' => (int) $this->withdrawal->id,
                'withdrawal_code' => $code,
                'url' => "/admin/withdrawals/{$this->withdrawal->id}",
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
