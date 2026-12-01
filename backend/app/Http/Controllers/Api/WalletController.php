<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public function __construct(
        protected WalletServiceInterface $walletService
    ) {}

    /**
     * Retrieve the authenticated user's coin wallet details and top-up packages.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        try {
            $wallet = $this->walletService->getOrCreateWallet($user);
            $topUpInfo = $this->walletService->getTopUpPackages();

            return response()->json([
                'status' => 'success',
                'data' => [
                    'user_id' => $user->id,
                    'balance' => (int) $wallet->balance,
                    'currency' => 'COIN',
                    'updated_at' => $wallet->updated_at?->toISOString(),
                    'exchange_rate' => $topUpInfo['rate'],
                    'packages' => $topUpInfo['packages'],
                    'payment_method' => $topUpInfo['payment_method'],
                    'payment_notice' => $topUpInfo['payment_notice'],
                ],
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() === '42S02' || str_contains($e->getMessage(), "doesn't exist")) {
                report($e);
                return response()->json([
                    'status' => 'success',
                    'data' => [
                        'user_id' => $user->id,
                        'balance' => 0,
                        'currency' => 'COIN',
                        'updated_at' => null,
                        'exchange_rate' => 1000,
                        'packages' => config('coin.packages', []),
                        'payment_method' => 'bank_transfer_qr',
                        'payment_notice' => 'Chuyển khoản chính xác số tiền và nội dung chuyển khoản hiển thị trên màn hình.',
                    ],
                ]);
            }
            throw $e;
        }
    }

    /**
     * Retrieve standard coin top-up packages and exchange rate.
     */
    public function packages(Request $request): JsonResponse
    {
        $data = $this->walletService->getTopUpPackages();

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * Retrieve the transaction history ledger for the user.
     */
    public function transactions(Request $request): JsonResponse
    {
        $user = $request->user();
        $limit = min(max($request->integer('limit', $request->integer('per_page', 15)), 1), 100);
        $type = $request->query('type');

        $transactions = $this->walletService->getTransactions($user, $limit, $type);

        return response()->json([
            'status' => 'success',
            'data' => $transactions,
        ]);
    }

    /**
     * Claim demo faucet coins (Deprecated / Discontinued).
     */
    public function faucet(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'error_code' => 'FAUCET_DISCONTINUED',
            'message' => 'Tính năng nhận Coin miễn phí hàng ngày đã ngừng hoạt động.',
        ], 410);
    }
}
