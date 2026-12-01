<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmPaidWithdrawalRequest;
use App\Http\Requests\MarkFailedWithdrawalRequest;
use App\Http\Requests\ReconcileWalletWithdrawableRequest;
use App\Http\Requests\RejectWithdrawalRequest;
use App\Http\Requests\RevealWithdrawalBankAccountRequest;
use App\Http\Requests\StartProcessingWithdrawalRequest;
use App\Services\Contracts\CreatorWithdrawalServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminWithdrawalController extends Controller
{
    public function __construct(
        protected CreatorWithdrawalServiceInterface $withdrawalService
    ) {}

    /**
     * List all creator withdrawal requests with filtering, search, pagination, and stats.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $result = $this->withdrawalService->listAdminWithdrawals(
            admin: $request->user(),
            filters: [
                'status' => $request->query('status'),
                'creator_id' => $request->query('creator_id'),
                'q' => $request->query('q'),
                'start_date' => $request->query('start_date'),
                'end_date' => $request->query('end_date'),
            ],
            perPage: $perPage
        );

        $paginator = $result['paginator'];

        return response()->json([
            'status' => 'success',
            'data' => $paginator->items(),
            'stats' => $result['stats'],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Get single withdrawal request detail (account number masked by default).
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $detail = $this->withdrawalService->getAdminWithdrawalDetail($request->user(), $id);

        return response()->json([
            'status' => 'success',
            'data' => $detail,
        ]);
    }

    /**
     * Explicitly reveal decrypted bank account number for Admin transfer verification (audited, non-cacheable).
     */
    public function revealBankAccount(RevealWithdrawalBankAccountRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();

        $data = $this->withdrawalService->revealAdminBankAccountNumber(
            admin: $request->user(),
            requestId: $id,
            reason: $validated['reason'],
            ipAddress: $request->ip(),
            userAgent: $request->userAgent()
        );

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ])->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /**
     * Stream withdrawal QR snapshot securely to authorized Admin (non-cacheable).
     */
    public function qr(Request $request, int $id): BinaryFileResponse
    {
        $path = $this->withdrawalService->getAdminWithdrawalQrPath($request->user(), $id);

        return response()->file($path, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /**
     * Transition pending -> processing.
     */
    public function startProcessing(StartProcessingWithdrawalRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $idempotencyKey = $request->header('X-Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

        $this->withdrawalService->startProcessing(
            admin: $request->user(),
            requestId: $id,
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã tiếp nhận và chuyển yêu cầu rút tiền sang trạng thái đang xử lý.',
            'data' => $this->withdrawalService->getAdminWithdrawalDetail($request->user(), $id),
        ]);
    }

    /**
     * Confirm bank transfer completed (processing -> paid) without deducting coins again.
     */
    public function confirmPaid(ConfirmPaidWithdrawalRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $idempotencyKey = $request->header('X-Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);
        $note = $validated['note'] ?? ($validated['reason'] ?? null);

        $this->withdrawalService->confirmPaid(
            admin: $request->user(),
            requestId: $id,
            bankTransactionReference: $validated['bank_transaction_reference'] ?? null,
            note: $note,
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã xác nhận chuyển khoản thành công cho yêu cầu rút tiền.',
            'data' => $this->withdrawalService->getAdminWithdrawalDetail($request->user(), $id),
        ]);
    }

    /**
     * Reject a pending withdrawal request (pending -> rejected) and refund held coins.
     */
    public function reject(RejectWithdrawalRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $idempotencyKey = $request->header('X-Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

        $this->withdrawalService->rejectWithdrawal(
            admin: $request->user(),
            requestId: $id,
            reason: $validated['reason'],
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã từ chối yêu cầu rút tiền và hoàn lại Coin vào ví Creator.',
            'data' => $this->withdrawalService->getAdminWithdrawalDetail($request->user(), $id),
        ]);
    }

    /**
     * Mark a processing withdrawal as verified bank transfer failure (processing -> failed) and refund held coins.
     */
    public function markFailed(MarkFailedWithdrawalRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $idempotencyKey = $request->header('X-Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

        $this->withdrawalService->markFailed(
            admin: $request->user(),
            requestId: $id,
            reason: $validated['reason'],
            bankErrorCode: $validated['bank_error_code'] ?? null,
            metadata: is_array($validated['metadata'] ?? null) ? $validated['metadata'] : [],
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã ghi nhận giao dịch chuyển khoản thất bại và hoàn lại Coin vào ví Creator.',
            'data' => $this->withdrawalService->getAdminWithdrawalDetail($request->user(), $id),
        ]);
    }

    /**
     * Inspect wallet withdrawable reconciliation details.
     */
    public function getReconciliation(Request $request, int $walletId): JsonResponse
    {
        $data = $this->withdrawalService->getWalletReconciliationDetails($request->user(), $walletId);

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * Manually reconcile a flagged wallet's withdrawable balance with audit ledger.
     */
    public function reconcileWallet(ReconcileWalletWithdrawableRequest $request, int $walletId): JsonResponse
    {
        $validated = $request->validated();
        $idempotencyKey = $request->header('X-Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

        $result = $this->withdrawalService->reconcileWalletWithdrawable(
            admin: $request->user(),
            walletId: $walletId,
            targetWithdrawableBalance: (int) $validated['target_withdrawable_balance'],
            reason: $validated['reason'],
            evidenceReference: $validated['evidence_reference'],
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Đã đối soát số dư đủ điều kiện rút và ghi nhận sổ cái kiểm toán thành công.',
            'data' => $result,
        ]);
    }
}
