<?php

namespace App\Services\Contracts;

use App\Models\CoinPaymentOrder;
use App\Models\CoinPaymentSetting;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface CoinPaymentServiceInterface
{
    /**
     * Create a new payment order for coin top-up after user accepts mandatory policy.
     */
    public function createOrder(User $user, string $packageId, bool $policyAccepted, ?string $policyVersion = null): CoinPaymentOrder;

    /**
     * Retrieve paginated payment orders belonging to the user.
     */
    public function getUserOrders(User $user, int $perPage = 15, ?string $status = null): LengthAwarePaginator;

    /**
     * Retrieve a specific order belonging to the user by ID or order_code (anti-IDOR).
     */
    public function getUserOrder(User $user, int|string $idOrCode): CoinPaymentOrder;

    /**
     * Cancel an unconfirmed payment order by the user.
     */
    public function cancelUserOrder(User $user, int $orderId): CoinPaymentOrder;

    /**
     * Mark an order as awaiting admin verification by the user.
     */
    public function markAsAwaitingVerification(User $user, int $orderId): CoinPaymentOrder;

    /**
     * Confirm received funds and credit coins to the user wallet (Admin only).
     */
    public function confirmOrder(int $orderId, User $admin, ?string $bankReference = null, ?string $note = null): CoinPaymentOrder;

    /**
     * Reject a payment order with required rejection reason (Admin only).
     */
    public function rejectOrder(int $orderId, User $admin, string $reason): CoinPaymentOrder;

    /**
     * Retrieve paginated payment orders with filtering for Admin.
     *
     * @param array<string, mixed> $filters
     */
    public function getAdminOrders(array $filters, int $perPage = 20): LengthAwarePaginator;

    /**
     * Retrieve statistical metrics for the Admin payment dashboard.
     *
     * @return array<string, mixed>
     */
    public function getAdminStats(): array;

    /**
     * Retrieve the current payment settings.
     */
    public function getSettings(): CoinPaymentSetting;

    /**
     * Update payment settings (Admin only).
     *
     * @param array<string, mixed> $data
     */
    public function updateSettings(array $data, User $admin): CoinPaymentSetting;

    /**
     * Send a test email to the configured notification address (Admin only).
     */
    public function sendTestEmail(string $targetEmail, User $admin): bool;
}
