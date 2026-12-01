<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCoinPaymentOrderRequest;
use App\Services\Contracts\CoinPaymentServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CoinPaymentOrderController extends Controller
{
    public function __construct(
        protected CoinPaymentServiceInterface $paymentService
    ) {}

    /**
     * Create a new payment order for coin top-up.
     */
    public function store(StoreCoinPaymentOrderRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $order = $this->paymentService->createOrder(
            user: $user,
            packageId: $validated['package_id'],
            policyAccepted: (bool) $validated['policy_accepted'],
            policyVersion: $validated['policy_version'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Tạo đơn nạp Coin thành công. Vui lòng chuyển khoản đúng số tiền và nội dung.',
            'data' => $order,
        ], 201);
    }

    /**
     * Retrieve user's payment orders history.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $perPage = $request->integer('per_page', 15);
        $status = $request->query('status');

        $orders = $this->paymentService->getUserOrders($user, $perPage, $status);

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
     * Retrieve a specific payment order for the user.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $order = $this->paymentService->getUserOrder($user, $id);

        return response()->json([
            'status' => 'success',
            'data' => $order,
        ]);
    }

    /**
     * Cancel an active payment order by user.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $order = $this->paymentService->cancelUserOrder($user, $id);

        return response()->json([
            'status' => 'success',
            'message' => 'Đã hủy đơn nạp Coin thành công.',
            'data' => $order,
        ]);
    }

    /**
     * User notifies that they have transferred money (awaiting verification).
     */
    public function transferred(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $order = $this->paymentService->markAsAwaitingVerification($user, $id);

        return response()->json([
            'status' => 'success',
            'message' => 'Hệ thống đã ghi nhận thông báo chuyển khoản của bạn. Vui lòng chờ Quản trị viên đối chiếu và xác nhận.',
            'data' => $order,
        ]);
    }
}
