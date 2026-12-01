<?php

namespace App\Services;

use App\Mail\CoinPaymentConfirmedUserMail;
use App\Mail\NewCoinPaymentOrderAdminMail;
use App\Mail\PaymentTestMail;
use App\Models\CoinPaymentAudit;
use App\Models\CoinPaymentOrder;
use App\Models\CoinPaymentSetting;
use App\Models\User;
use App\Services\Contracts\CoinPaymentServiceInterface;
use App\Services\Contracts\WalletServiceInterface;
use App\Services\NotificationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class CoinPaymentService implements CoinPaymentServiceInterface
{
    protected NotificationService $notificationService;

    public function __construct(
        protected WalletServiceInterface $walletService,
        ?NotificationService $notificationService = null
    ) {
        $this->notificationService = $notificationService ?? app(NotificationService::class);
    }

    /**
     * Normalize user display name or email for bank transfer content:
     * Uppercase, Vietnamese accents removed, non-alphanumeric removed, max 16 chars.
     */
    public static function normalizeTransferName(string $name): string
    {
        $str = preg_replace('/[áàảãạăắằẳẵặâấầẩẫậ]/u', 'a', $name);
        $str = preg_replace('/[ÁÀẢÃẠĂẮẰẲẴẶÂẤẦẨẪẬ]/u', 'A', (string) $str);
        $str = preg_replace('/[éèẻẽẹêếềểễệ]/u', 'e', (string) $str);
        $str = preg_replace('/[ÉÈẺẼẸÊẾỀỂỄỆ]/u', 'E', (string) $str);
        $str = preg_replace('/[íìỉĩị]/u', 'i', (string) $str);
        $str = preg_replace('/[ÍÌỈĨỊ]/u', 'I', (string) $str);
        $str = preg_replace('/[óòỏõọôốồổỗộơớờởỡợ]/u', 'o', (string) $str);
        $str = preg_replace('/[ÓÒỎÕỌÔỐỒỔỖỘƠỚỜỞỠỢ]/u', 'O', (string) $str);
        $str = preg_replace('/[úùủũụưứừửữự]/u', 'u', (string) $str);
        $str = preg_replace('/[ÚÙỦŨỤƯỨỪỬỮỰ]/u', 'U', (string) $str);
        $str = preg_replace('/[ýỳỷỹỵ]/u', 'y', (string) $str);
        $str = preg_replace('/[ÝỲỶỸỴ]/u', 'Y', (string) $str);
        $str = preg_replace('/[đ]/u', 'd', (string) $str);
        $str = preg_replace('/[Đ]/u', 'D', (string) $str);

        // Remove non-alphanumeric characters
        $str = preg_replace('/[^A-Za-z0-9]/', '', (string) $str);
        $str = strtoupper(trim((string) $str));

        if (empty($str)) {
            $str = 'USER';
        }

        return substr($str, 0, 16);
    }

    /**
     * Generate an 8-character unique uppercase alphanumeric order code starting with 'BT'.
     */
    public static function generateOrderCode(): string
    {
        $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $attempts = 0;

        do {
            $code = 'BT';
            for ($i = 0; $i < 6; $i++) {
                $code .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $attempts++;
            if ($attempts > 50) {
                $code = 'BT' . strtoupper(substr(md5(uniqid((string) mt_rand(), true)), 0, 6));
            }
        } while (CoinPaymentOrder::where('order_code', $code)->exists());

        return $code;
    }

    /**
     * Create a new payment order for coin top-up after user accepts mandatory policy.
     */
    public function createOrder(User $user, string $packageId, bool $policyAccepted, ?string $policyVersion = null): CoinPaymentOrder
    {
        if (! $policyAccepted) {
            abort(422, 'Bạn phải đọc và đồng ý với Chính sách thanh toán của BlueToon trước khi tạo đơn hàng.');
        }

        // Limit active pending orders per user to prevent flooding (max 5)
        $activePendingCount = CoinPaymentOrder::where('user_id', $user->id)
            ->whereIn('status', [CoinPaymentOrder::STATUS_PENDING, CoinPaymentOrder::STATUS_AWAITING_VERIFICATION])
            ->where('expires_at', '>', now())
            ->count();

        if ($activePendingCount >= 5) {
            abort(429, 'Bạn đang có nhiều đơn nạp Coin đang chờ xử lý. Vui lòng hoàn tất hoặc hủy bớt đơn cũ trước khi tạo đơn mới.');
        }

        // Find package strictly from backend configuration (never trust client amounts)
        $package = collect(config('coin.packages', []))->firstWhere('id', $packageId);
        if (! $package) {
            abort(422, 'Gói nạp Coin được chọn không tồn tại hoặc không hợp lệ.');
        }

        $settings = CoinPaymentSetting::getActive();
        $orderCode = static::generateOrderCode();
        $transferName = static::normalizeTransferName($user->name ?: (explode('@', $user->email)[0] ?? 'USER'));
        $transferContent = "{$transferName} {$orderCode} NAPCOIN";

        $amount = (int) $package['final_price'];
        $expirationMinutes = max(5, (int) $settings->qr_expiration_minutes);
        $expiresAt = now()->addMinutes($expirationMinutes);

        // Generate dynamic VietQR Quicklink URL according to EMVCo standard
        $qrUrl = "https://img.vietqr.io/image/{$settings->bank_bin}-{$settings->account_number}-compact2.png?amount={$amount}&addInfo=" . urlencode($transferContent) . "&accountName=" . urlencode($settings->account_name);

        $order = CoinPaymentOrder::create([
            'user_id' => $user->id,
            'order_code' => $orderCode,
            'package_id' => $package['id'],
            'coin_amount' => (int) $package['coins'],
            'payment_amount' => $amount,
            'bank_code' => $settings->bank_name,
            'bank_bin' => $settings->bank_bin,
            'bank_account_number' => $settings->account_number,
            'bank_account_name' => $settings->account_name,
            'transfer_content' => $transferContent,
            'status' => CoinPaymentOrder::STATUS_PENDING,
            'qr_url' => $qrUrl,
            'policy_version' => $policyVersion ?: $settings->policy_version,
            'policy_accepted_at' => now(),
            'expires_at' => $expiresAt,
        ]);

        // Audit log
        CoinPaymentAudit::create([
            'payment_order_id' => $order->id,
            'admin_id' => null,
            'action' => 'created',
            'old_status' => null,
            'new_status' => CoinPaymentOrder::STATUS_PENDING,
            'reason' => 'Người dùng tạo đơn nạp Coin qua chuyển khoản ngân hàng',
            'metadata' => [
                'package_id' => $package['id'],
                'coin_amount' => $order->coin_amount,
                'payment_amount' => $order->payment_amount,
                'policy_version' => $order->policy_version,
            ],
            'created_at' => now(),
        ]);

        // Send email notification to Admin safely without breaking order creation
        if ($settings->email_notification_enabled && ! empty($settings->email_notification)) {
            try {
                Mail::to($settings->email_notification)->queue(new NewCoinPaymentOrderAdminMail($order));
            } catch (\Throwable $e) {
                try {
                    Mail::to($settings->email_notification)->send(new NewCoinPaymentOrderAdminMail($order));
                } catch (\Throwable $err) {
                    Log::error('Failed to send admin notification email for order ' . $order->order_code . ': ' . $err->getMessage());
                }
            }
        }

        return $order;
    }

    /**
     * Retrieve paginated payment orders belonging to the user.
     */
    public function getUserOrders(User $user, int $perPage = 15, ?string $status = null): LengthAwarePaginator
    {
        // Auto-mark expired orders for this user
        CoinPaymentOrder::where('user_id', $user->id)
            ->whereIn('status', [CoinPaymentOrder::STATUS_PENDING, CoinPaymentOrder::STATUS_AWAITING_VERIFICATION])
            ->where('expires_at', '<', now())
            ->update(['status' => CoinPaymentOrder::STATUS_EXPIRED]);

        $query = CoinPaymentOrder::where('user_id', $user->id)->orderBy('id', 'desc');

        if ($status && in_array($status, CoinPaymentOrder::STATUSES, true)) {
            $query->where('status', $status);
        }

        return $query->paginate(min(max($perPage, 1), 50));
    }

    /**
     * Retrieve a specific order belonging to the user by ID or order_code (anti-IDOR).
     */
    public function getUserOrder(User $user, int|string $idOrCode): CoinPaymentOrder
    {
        $query = CoinPaymentOrder::where('user_id', $user->id);

        if (is_numeric($idOrCode)) {
            $query->where('id', (int) $idOrCode);
        } else {
            $query->where('order_code', strtoupper((string) $idOrCode));
        }

        $order = $query->firstOrFail();

        // Check if expired
        if (in_array($order->status, [CoinPaymentOrder::STATUS_PENDING, CoinPaymentOrder::STATUS_AWAITING_VERIFICATION], true) && $order->expires_at?->isPast()) {
            $order->status = CoinPaymentOrder::STATUS_EXPIRED;
            $order->save();
        }

        return $order;
    }

    /**
     * Cancel an unconfirmed payment order by the user.
     */
    public function cancelUserOrder(User $user, int $orderId): CoinPaymentOrder
    {
        $order = CoinPaymentOrder::where('user_id', $user->id)
            ->where('id', $orderId)
            ->firstOrFail();

        if (! $order->canBeCancelled()) {
            abort(422, 'Không thể hủy đơn hàng ở trạng thái hiện tại.');
        }

        $oldStatus = $order->status;
        $order->status = CoinPaymentOrder::STATUS_CANCELLED;
        $order->save();

        CoinPaymentAudit::create([
            'payment_order_id' => $order->id,
            'admin_id' => null,
            'action' => 'cancelled_by_user',
            'old_status' => $oldStatus,
            'new_status' => CoinPaymentOrder::STATUS_CANCELLED,
            'reason' => 'Người dùng tự hủy đơn hàng',
            'created_at' => now(),
        ]);

        return $order;
    }

    /**
     * Mark an order as awaiting admin verification by the user.
     */
    public function markAsAwaitingVerification(User $user, int $orderId): CoinPaymentOrder
    {
        $order = CoinPaymentOrder::where('user_id', $user->id)
            ->where('id', $orderId)
            ->firstOrFail();

        if ($order->status === CoinPaymentOrder::STATUS_PAID) {
            return $order;
        }

        if ($order->status === CoinPaymentOrder::STATUS_CANCELLED || $order->status === CoinPaymentOrder::STATUS_REJECTED) {
            abort(422, 'Không thể chuyển trạng thái đơn hàng đã bị hủy hoặc từ chối.');
        }

        // Section 5.4 Backend Protection: Check expiration
        if ($order->isExpired() || $order->status === CoinPaymentOrder::STATUS_EXPIRED) {
            if ($order->status !== CoinPaymentOrder::STATUS_EXPIRED) {
                CoinPaymentOrder::where('id', $order->id)->update(['status' => CoinPaymentOrder::STATUS_EXPIRED]);
            }
            abort(422, 'Giao dịch này đã hết hạn thanh toán.');
        }

        if ($order->status === CoinPaymentOrder::STATUS_PENDING) {
            $order->status = CoinPaymentOrder::STATUS_AWAITING_VERIFICATION;
            $order->save();

            CoinPaymentAudit::create([
                'payment_order_id' => $order->id,
                'admin_id' => null,
                'action' => 'user_transferred',
                'old_status' => CoinPaymentOrder::STATUS_PENDING,
                'new_status' => CoinPaymentOrder::STATUS_AWAITING_VERIFICATION,
                'reason' => 'Người dùng bấm xác nhận đã chuyển khoản thành công',
                'created_at' => now(),
            ]);

            // Requirement 3.2 A: Send email to Admin
            $settings = CoinPaymentSetting::getActive();
            if ($settings->email_notification_enabled && ! empty($settings->email_notification)) {
                try {
                    Mail::to($settings->email_notification)->queue(new NewCoinPaymentOrderAdminMail($order));
                } catch (\Throwable $e) {
                    try {
                        Mail::to($settings->email_notification)->send(new NewCoinPaymentOrderAdminMail($order));
                    } catch (\Throwable $err) {
                        Log::error('Failed to send admin notification email for transferred order ' . $order->order_code . ': ' . $err->getMessage());
                    }
                }
            }

            // Requirement 3.2 B: Real-time notification to all active admins
            try {
                $this->notificationService->notifyCoinPaymentSubmitted($order);
            } catch (\Throwable $e) {
                Log::error('Failed to dispatch realtime notification for submitted order ' . $order->order_code . ': ' . $e->getMessage());
            }
        }

        return $order;
    }

    /**
     * Confirm received funds and credit coins to the user wallet (Admin only).
     */
    public function confirmOrder(int $orderId, User $admin, ?string $bankReference = null, ?string $note = null): CoinPaymentOrder
    {
        if ($admin->role !== 'admin') {
            abort(403, 'Chỉ Quản trị viên mới có quyền xác nhận đơn nạp Coin.');
        }

        $preCheck = CoinPaymentOrder::findOrFail($orderId);
        if ($preCheck->isExpired() || $preCheck->status === CoinPaymentOrder::STATUS_EXPIRED) {
            if ($preCheck->status !== CoinPaymentOrder::STATUS_EXPIRED) {
                CoinPaymentOrder::where('id', $orderId)->update(['status' => CoinPaymentOrder::STATUS_EXPIRED]);
            }
            abort(422, 'Giao dịch này đã hết hạn thanh toán. Không thể duyệt giao dịch.');
        }

        return DB::transaction(function () use ($orderId, $admin, $bankReference, $note) {
            $order = CoinPaymentOrder::where('id', $orderId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->isPaid()) {
                abort(422, 'Đơn nạp Coin này đã được xác nhận thanh toán trước đó.');
            }

            if ($order->status === CoinPaymentOrder::STATUS_CANCELLED) {
                abort(422, 'Không thể xác nhận đơn nạp Coin đã bị hủy.');
            }

            if ($order->status === CoinPaymentOrder::STATUS_REJECTED) {
                abort(422, 'Không thể xác nhận đơn nạp Coin đã bị từ chối.');
            }

            // Section 5.4 Backend Protection: Check expiration
            if ($order->isExpired() || $order->status === CoinPaymentOrder::STATUS_EXPIRED) {
                abort(422, 'Giao dịch này đã hết hạn thanh toán. Không thể duyệt giao dịch.');
            }

            // Check if bank reference was already used for another paid order
            if ($bankReference) {
                $duplicateRef = CoinPaymentOrder::where('bank_reference', $bankReference)
                    ->where('id', '!=', $order->id)
                    ->where('status', CoinPaymentOrder::STATUS_PAID)
                    ->exists();

                if ($duplicateRef) {
                    abort(422, "Mã tham chiếu ngân hàng '{$bankReference}' đã được sử dụng cho một đơn nạp khác.");
                }
            }

            // Credit coins to user wallet via WalletService
            $this->walletService->creditTopUp($order->user, $order, $admin);

            $oldStatus = $order->status;
            $order->status = CoinPaymentOrder::STATUS_PAID;
            $order->paid_at = now();
            $order->verified_by = $admin->id;
            $order->bank_reference = $bankReference;
            $order->save();

            CoinPaymentAudit::create([
                'payment_order_id' => $order->id,
                'admin_id' => $admin->id,
                'action' => 'confirmed',
                'old_status' => $oldStatus,
                'new_status' => CoinPaymentOrder::STATUS_PAID,
                'reason' => $note ?: 'Xác nhận đã nhận tiền qua chuyển khoản ngân hàng',
                'metadata' => [
                    'bank_reference' => $bankReference,
                    'admin_name' => $admin->name,
                    'credited_coins' => $order->coin_amount,
                ],
                'created_at' => now(),
            ]);

            // Send confirmation email to user safely
            if ($order->user && ! empty($order->user->email)) {
                try {
                    Mail::to($order->user->email)->send(new CoinPaymentConfirmedUserMail($order));
                } catch (\Throwable $e) {
                    Log::error('Failed to send confirmation email to user: ' . $e->getMessage());
                }
            }

            // Requirement 4: Send real-time notification to user strictly AFTER transaction commits!
            DB::afterCommit(function () use ($order, $admin) {
                try {
                    $this->notificationService->notifyCoinPaymentApproved($order, $admin);
                } catch (\Throwable $e) {
                    Log::error('Failed to notify coin payment approved: ' . $e->getMessage());
                }
            });

            return $order;
        });
    }

    /**
     * Reject a payment order with required rejection reason (Admin only).
     */
    public function rejectOrder(int $orderId, User $admin, string $reason): CoinPaymentOrder
    {
        if ($admin->role !== 'admin') {
            abort(403, 'Chỉ Quản trị viên mới có quyền từ chối đơn nạp Coin.');
        }

        $reason = trim($reason);
        if (empty($reason)) {
            abort(422, 'Vui lòng cung cấp lý do từ chối giao dịch.');
        }

        $preCheck = CoinPaymentOrder::findOrFail($orderId);
        if ($preCheck->isExpired() || $preCheck->status === CoinPaymentOrder::STATUS_EXPIRED) {
            if ($preCheck->status !== CoinPaymentOrder::STATUS_EXPIRED) {
                CoinPaymentOrder::where('id', $orderId)->update(['status' => CoinPaymentOrder::STATUS_EXPIRED]);
            }
            abort(422, 'Giao dịch này đã hết hạn thanh toán. Không thể từ chối giao dịch.');
        }

        return DB::transaction(function () use ($orderId, $admin, $reason) {
            $order = CoinPaymentOrder::where('id', $orderId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->isPaid()) {
                abort(422, 'Không thể từ chối đơn hàng đã được xác nhận thanh toán.');
            }

            if ($order->status === CoinPaymentOrder::STATUS_CANCELLED) {
                abort(422, 'Không thể từ chối đơn hàng đã bị hủy.');
            }

            // Section 5.4 Backend Protection: Check expiration
            if ($order->isExpired() || $order->status === CoinPaymentOrder::STATUS_EXPIRED) {
                abort(422, 'Giao dịch này đã hết hạn thanh toán. Không thể từ chối giao dịch.');
            }

            $oldStatus = $order->status;
            $order->status = CoinPaymentOrder::STATUS_REJECTED;
            $order->rejection_reason = $reason;
            $order->save();

            CoinPaymentAudit::create([
                'payment_order_id' => $order->id,
                'admin_id' => $admin->id,
                'action' => 'rejected',
                'old_status' => $oldStatus,
                'new_status' => CoinPaymentOrder::STATUS_REJECTED,
                'reason' => $reason,
                'metadata' => [
                    'admin_name' => $admin->name,
                ],
                'created_at' => now(),
            ]);

            return $order;
        });
    }

    /**
     * Retrieve paginated payment orders with filtering for Admin.
     */
    public function getAdminOrders(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        // Auto-mark expired pending and awaiting verification orders
        CoinPaymentOrder::whereIn('status', [CoinPaymentOrder::STATUS_PENDING, CoinPaymentOrder::STATUS_AWAITING_VERIFICATION])
            ->where('expires_at', '<', now())
            ->update(['status' => CoinPaymentOrder::STATUS_EXPIRED]);

        $query = CoinPaymentOrder::with(['user:id,name,email', 'verifier:id,name,email'])
            ->orderBy('id', 'desc');

        if (! empty($filters['q'])) {
            $q = trim((string) $filters['q']);
            $query->where(function ($sub) use ($q) {
                $sub->where('order_code', 'like', "%{$q}%")
                    ->orWhere('transfer_content', 'like', "%{$q}%")
                    ->orWhere('bank_reference', 'like', "%{$q}%")
                    ->orWhereHas('user', function ($u) use ($q) {
                        $u->where('name', 'like', "%{$q}%")
                            ->orWhere('email', 'like', "%{$q}%");
                    });
            });
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', $filters['start_date'] . ' 00:00:00');
        }

        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<=', $filters['end_date'] . ' 23:59:59');
        }

        return $query->paginate(min(max($perPage, 1), 100));
    }

    /**
     * Retrieve statistical metrics for the Admin payment dashboard.
     */
    public function getAdminStats(): array
    {
        $today = now()->startOfDay();

        $ordersToday = CoinPaymentOrder::where('created_at', '>=', $today)->count();
        $pendingCount = CoinPaymentOrder::where('status', CoinPaymentOrder::STATUS_PENDING)->count();
        $awaitingCount = CoinPaymentOrder::where('status', CoinPaymentOrder::STATUS_AWAITING_VERIFICATION)->count();
        $paidCount = CoinPaymentOrder::where('status', CoinPaymentOrder::STATUS_PAID)->count();
        $expiredCount = CoinPaymentOrder::where('status', CoinPaymentOrder::STATUS_EXPIRED)->count();
        $totalConfirmedAmount = (int) CoinPaymentOrder::where('status', CoinPaymentOrder::STATUS_PAID)->sum('payment_amount');
        $totalIssuedCoins = (int) CoinPaymentOrder::where('status', CoinPaymentOrder::STATUS_PAID)->sum('coin_amount');

        return [
            'today_orders_count' => $ordersToday,
            'pending_count' => $pendingCount,
            'awaiting_verification_count' => $awaitingCount,
            'paid_count' => $paidCount,
            'expired_count' => $expiredCount,
            'total_confirmed_amount' => $totalConfirmedAmount,
            'total_issued_coins' => $totalIssuedCoins,
        ];
    }

    /**
     * Retrieve the current payment settings.
     */
    public function getSettings(): CoinPaymentSetting
    {
        return CoinPaymentSetting::getActive();
    }

    /**
     * Update payment settings (Admin only).
     */
    public function updateSettings(array $data, User $admin): CoinPaymentSetting
    {
        if ($admin->role !== 'admin') {
            abort(403, 'Chỉ Quản trị viên mới có quyền cập nhật cấu hình thanh toán.');
        }

        $settings = CoinPaymentSetting::getActive();

        $settings->fill([
            'bank_name' => $data['bank_name'] ?? $settings->bank_name,
            'bank_bin' => $data['bank_bin'] ?? $settings->bank_bin,
            'account_number' => $data['account_number'] ?? $settings->account_number,
            'account_name' => strtoupper(trim((string) ($data['account_name'] ?? $settings->account_name))),
            'qr_image_path' => array_key_exists('qr_image_path', $data) ? $data['qr_image_path'] : $settings->qr_image_path,
            'email_notification' => array_key_exists('email_notification', $data) ? $data['email_notification'] : $settings->email_notification,
            'email_notification_enabled' => isset($data['email_notification_enabled']) ? (bool) $data['email_notification_enabled'] : $settings->email_notification_enabled,
            'qr_expiration_minutes' => isset($data['qr_expiration_minutes']) ? max(5, (int) $data['qr_expiration_minutes']) : $settings->qr_expiration_minutes,
            'payment_notice' => $data['payment_notice'] ?? $settings->payment_notice,
            'policy_version' => $data['policy_version'] ?? $settings->policy_version,
            'policy_content' => $data['policy_content'] ?? $settings->policy_content,
        ]);

        $settings->save();

        return $settings;
    }

    /**
     * Send a test email to the configured notification address (Admin only).
     */
    public function sendTestEmail(string $targetEmail, User $admin): bool
    {
        if ($admin->role !== 'admin') {
            abort(403, 'Chỉ Quản trị viên mới có quyền thực hiện thao tác này.');
        }

        try {
            Mail::to($targetEmail)->send(new PaymentTestMail($admin));
            return true;
        } catch (\Throwable $e) {
            Log::error('Send test payment email failed: ' . $e->getMessage());
            throw $e;
        }
    }
}
