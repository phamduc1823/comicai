<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmCoinPaymentOrderRequest;
use App\Http\Requests\RejectCoinPaymentOrderRequest;
use App\Models\CoinPaymentOrder;
use App\Services\Contracts\CoinPaymentServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminCoinPaymentOrderController extends Controller
{
    public function __construct(
        protected CoinPaymentServiceInterface $paymentService
    ) {}

    /**
     * Retrieve paginated coin payment orders for Admin.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = [
            'q' => $request->query('q'),
            'status' => $request->query('status'),
            'start_date' => $request->query('start_date'),
            'end_date' => $request->query('end_date'),
        ];
        $perPage = $request->integer('per_page', 20);

        $orders = $this->paymentService->getAdminOrders($filters, $perPage);

        return response()->json([
            'status' => 'success',
            'data' => $orders->items(),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    /**
     * Retrieve summary statistics for coin payment orders dashboard.
     */
    public function stats(): JsonResponse
    {
        $stats = $this->paymentService->getAdminStats();

        return response()->json([
            'status' => 'success',
            'data' => $stats,
        ]);
    }

    /**
     * View detailed payment order including audit trail.
     */
    public function show(int $id): JsonResponse
    {
        $order = CoinPaymentOrder::with(['user:id,name,email', 'verifier:id,name,email', 'audits.admin:id,name,email'])
            ->findOrFail($id);

        if (in_array($order->status, [CoinPaymentOrder::STATUS_PENDING, CoinPaymentOrder::STATUS_AWAITING_VERIFICATION], true) && $order->expires_at?->isPast()) {
            $order->status = CoinPaymentOrder::STATUS_EXPIRED;
            $order->save();
        }

        return response()->json([
            'status' => 'success',
            'data' => $order,
        ]);
    }

    /**
     * Confirm received funds and credit coins to the user.
     */
    public function confirm(ConfirmCoinPaymentOrderRequest $request, int $id): JsonResponse
    {
        $admin = $request->user();
        $validated = $request->validated();

        $order = $this->paymentService->confirmOrder(
            orderId: $id,
            admin: $admin,
            bankReference: $validated['bank_reference'] ?? null,
            note: $validated['note'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => "Xác nhận đã nhận tiền thành công! Đã cộng {$order->coin_amount} Coin vào ví của người dùng.",
            'data' => $order->load(['user:id,name,email', 'verifier:id,name,email']),
        ]);
    }

    /**
     * Reject a payment order with reason.
     */
    public function reject(RejectCoinPaymentOrderRequest $request, int $id): JsonResponse
    {
        $admin = $request->user();
        $validated = $request->validated();

        $order = $this->paymentService->rejectOrder(
            orderId: $id,
            admin: $admin,
            reason: $validated['reason']
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã từ chối đơn nạp Coin.',
            'data' => $order->load(['user:id,name,email']),
        ]);
    }
}
