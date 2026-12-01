<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CancelCreatorWithdrawalRequest;
use App\Http\Requests\StoreCreatorBankAccountRequest;
use App\Http\Requests\StoreCreatorWithdrawalRequest;
use App\Http\Requests\UpdateCreatorBankAccountRequest;
use App\Services\Contracts\CreatorWithdrawalServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CreatorWithdrawalController extends Controller
{
    public function __construct(
        protected CreatorWithdrawalServiceInterface $withdrawalService
    ) {}

    /**
     * Get creator withdrawable balance summary and constraints.
     */
    public function balance(Request $request): JsonResponse
    {
        $data = $this->withdrawalService->getWithdrawableBalance($request->user());

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * List creator's bank accounts (masked account numbers only).
     */
    public function bankAccountsIndex(Request $request): JsonResponse
    {
        $accounts = $this->withdrawalService->listBankAccounts($request->user());

        return response()->json([
            'status' => 'success',
            'data' => $accounts,
        ]);
    }

    /**
     * Show single creator bank account detail (includes decrypted account number for owner).
     */
    public function bankAccountsShow(Request $request, int $id): JsonResponse
    {
        $account = $this->withdrawalService->getBankAccountDetail($request->user(), $id);

        return response()->json([
            'status' => 'success',
            'data' => $account,
        ]);
    }

    /**
     * Create a new encrypted creator bank account.
     */
    public function bankAccountsStore(StoreCreatorBankAccountRequest $request): JsonResponse
    {
        $account = $this->withdrawalService->createBankAccount(
            creator: $request->user(),
            data: $request->validated(),
            qrImage: $request->file('qr_image')
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã lưu tài khoản ngân hàng thành công.',
            'data' => $this->withdrawalService->getBankAccountDetail($request->user(), $account->id),
        ], 201);
    }

    /**
     * Update an existing creator bank account.
     */
    public function bankAccountsUpdate(UpdateCreatorBankAccountRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $account = $this->withdrawalService->updateBankAccount(
            creator: $request->user(),
            accountId: $id,
            data: $validated,
            qrImage: $request->file('qr_image'),
            removeQr: (bool) ($validated['remove_qr'] ?? false)
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã cập nhật tài khoản ngân hàng.',
            'data' => $this->withdrawalService->getBankAccountDetail($request->user(), $account->id),
        ]);
    }

    /**
     * Set a bank account as creator's default account.
     */
    public function bankAccountsSetDefault(Request $request, int $id): JsonResponse
    {
        $account = $this->withdrawalService->setDefaultBankAccount($request->user(), $id);

        return response()->json([
            'status' => 'success',
            'message' => 'Đã đặt làm tài khoản ngân hàng mặc định.',
            'data' => $this->withdrawalService->getBankAccountDetail($request->user(), $account->id),
        ]);
    }

    /**
     * Delete a creator bank account.
     */
    public function bankAccountsDestroy(Request $request, int $id): JsonResponse
    {
        $this->withdrawalService->deleteBankAccount($request->user(), $id);

        return response()->json([
            'status' => 'success',
            'message' => 'Đã xóa tài khoản ngân hàng.',
        ]);
    }

    /**
     * Stream private bank account QR image strictly to owning creator.
     */
    public function bankAccountsQr(Request $request, int $id): BinaryFileResponse
    {
        $path = $this->withdrawalService->getBankAccountQrPath($request->user(), $id);

        return response()->file($path);
    }

    /**
     * List creator's own withdrawal requests (paginated, masked bank info).
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $paginator = $this->withdrawalService->listWithdrawalRequests(
            creator: $request->user(),
            filters: ['status' => $request->query('status')],
            perPage: $perPage
        );

        return response()->json([
            'status' => 'success',
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Create a new creator withdrawal request with atomic escrow hold.
     */
    public function store(StoreCreatorWithdrawalRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $idempotencyKey = $request->header('X-Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

        $withdrawal = $this->withdrawalService->createWithdrawalRequest(
            creator: $request->user(),
            data: $validated,
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã gửi yêu cầu rút tiền thành công. Số dư đã được giữ chỗ an toàn.',
            'data' => $this->withdrawalService->getWithdrawalRequestDetail($request->user(), $withdrawal->id),
        ], 201);
    }

    /**
     * Show single withdrawal request detail owned by creator.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $detail = $this->withdrawalService->getWithdrawalRequestDetail($request->user(), $id);

        return response()->json([
            'status' => 'success',
            'data' => $detail,
        ]);
    }

    /**
     * Cancel a pending withdrawal request owned by creator.
     */
    public function cancel(CancelCreatorWithdrawalRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $withdrawal = $this->withdrawalService->cancelWithdrawalRequest(
            creator: $request->user(),
            requestId: $id,
            reason: $validated['reason'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã hủy yêu cầu rút tiền và hoàn lại Coin vào ví của bạn.',
            'data' => $this->withdrawalService->getWithdrawalRequestDetail($request->user(), $withdrawal->id),
        ]);
    }

    /**
     * Stream private withdrawal snapshot QR image strictly to owning creator.
     */
    public function withdrawalQr(Request $request, int $id): BinaryFileResponse
    {
        $path = $this->withdrawalService->getWithdrawalQrPath($request->user(), $id);

        return response()->file($path);
    }
}
