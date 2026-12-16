<?php

namespace App\Services\AI;

use App\Exceptions\IdempotencyPayloadMismatchException;
use App\Exceptions\InsufficientCoinsException;
use App\Models\CoinTransaction;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AI\Contracts\AiCoinBillingServiceInterface;
use App\Services\AI\Exceptions\AiBillingNotConfiguredException;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 0 AI Coin Billing Skeleton.
 *
 * IMPORTANT: Not attached to any live API route in Phase 0.
 * Never trusts client-supplied Coin prices; prices must be explicitly approved
 * and configured on the server via SystemSetting or config('ai.billing.coin_prices').
 */
class AiCoinBillingService implements AiCoinBillingServiceInterface
{
    public function __construct(
        protected WalletServiceInterface $walletService
    ) {}

    public function getApprovedPrice(string $feature): ?int
    {
        $settingPrice = SystemSetting::get("ai.billing.coin_prices.{$feature}");
        if ($settingPrice !== null && is_numeric($settingPrice) && (int) $settingPrice > 0) {
            return (int) $settingPrice;
        }

        $configPrice = config("ai.billing.coin_prices.{$feature}");
        if ($configPrice !== null && is_numeric($configPrice) && (int) $configPrice > 0) {
            return (int) $configPrice;
        }

        return null;
    }

    public function hasSufficientCoins(User $user, string $feature): bool
    {
        $price = $this->getApprovedPrice($feature);
        if ($price === null) {
            return false;
        }

        return $this->walletService->getBalance($user) >= $price;
    }

    public function charge(User $user, string $feature, string $idempotencyKey, array $context = []): array
    {
        $price = $this->getApprovedPrice($feature);
        if ($price === null) {
            throw new AiBillingNotConfiguredException($feature);
        }

        if (trim($idempotencyKey) === '') {
            throw new \InvalidArgumentException('Idempotency key is required for AI Coin billing.');
        }

        // Ignore any client-supplied price/amount fields when hashing payload
        $cleanContext = $context;
        unset($cleanContext['price'], $cleanContext['amount'], $cleanContext['coin_cost'], $cleanContext['idempotency_key']);
        $cleanContext['feature'] = $feature;
        $cleanContext['server_price'] = $price;
        ksort($cleanContext);
        $payloadHash = hash('sha256', json_encode($cleanContext));

        try {
            return DB::transaction(function () use ($user, $feature, $price, $idempotencyKey, $payloadHash, $context) {
                $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
                if (! $wallet) {
                    $this->walletService->getOrCreateWallet($user);
                    $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                }

                $existingTx = CoinTransaction::where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingTx) {
                    if ($existingTx->payload_hash && $existingTx->payload_hash !== $payloadHash) {
                        throw new IdempotencyPayloadMismatchException();
                    }

                    return [
                        'status' => 'replayed',
                        'transaction_id' => $existingTx->id,
                        'amount_debited' => (int) $existingTx->amount,
                        'remaining_balance' => (int) $wallet->balance,
                    ];
                }

                $balanceBefore = (int) $wallet->balance;
                if ($balanceBefore < $price) {
                    throw new InsufficientCoinsException();
                }

                $withdrawableBefore = (int) ($wallet->withdrawable_balance ?? 0);
                $withdrawableDebit = $this->walletService->calculateSpendingWithdrawableDebit($wallet, $price);
                $balanceAfter = $balanceBefore - $price;

                $wallet->balance = $balanceAfter;
                $wallet->withdrawable_balance = max(0, $withdrawableBefore - $withdrawableDebit);
                $wallet->save();

                $tx = CoinTransaction::create([
                    'wallet_id' => $wallet->id,
                    'user_id' => $user->id,
                    'type' => 'ai_usage_debit',
                    'amount' => $price,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'reference_type' => $context['reference_type'] ?? 'ai_feature',
                    'reference_id' => isset($context['reference_id']) ? (int) $context['reference_id'] : null,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'description' => "Sử dụng tính năng AI ({$feature})",
                    'created_at' => now(),
                ]);

                if ($withdrawableDebit > 0) {
                    $this->walletService->recordSpendingWithdrawableDebit(
                        wallet: $wallet,
                        withdrawableBefore: $withdrawableBefore,
                        withdrawableDebit: $withdrawableDebit,
                        tx: $tx,
                        description: "Chi tiêu Coin cho AI ({$feature})",
                        idempotencyKey: $idempotencyKey
                    );
                }

                return [
                    'status' => 'charged',
                    'transaction_id' => $tx->id,
                    'amount_debited' => $price,
                    'remaining_balance' => $balanceAfter,
                ];
            });
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'uk_user_idempotency') || str_contains($e->getMessage(), '1062')) {
                $existingTx = CoinTransaction::where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingTx) {
                    if ($existingTx->payload_hash && $existingTx->payload_hash !== $payloadHash) {
                        throw new IdempotencyPayloadMismatchException();
                    }

                    $wallet = Wallet::where('user_id', $user->id)->first();

                    return [
                        'status' => 'replayed',
                        'transaction_id' => $existingTx->id,
                        'amount_debited' => (int) $existingTx->amount,
                        'remaining_balance' => (int) ($wallet?->balance ?? 0),
                    ];
                }
            }

            throw $e;
        }
    }

    public function refundOnFailure(User $user, CoinTransaction $debitTransaction, string $reason, string $idempotencyKey): CoinTransaction
    {
        if ((int) $debitTransaction->user_id !== (int) $user->id) {
            throw new \InvalidArgumentException('Giao dịch không thuộc về người dùng này.');
        }

        if ($debitTransaction->type !== 'ai_usage_debit') {
            throw new \InvalidArgumentException('Chỉ hỗ trợ hoàn tiền cho giao dịch ai_usage_debit.');
        }

        return DB::transaction(function () use ($user, $debitTransaction, $reason, $idempotencyKey) {
            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->firstOrFail();

            $existingByKey = CoinTransaction::where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();
            if ($existingByKey) {
                return $existingByKey;
            }

            $existingRefund = CoinTransaction::where('refund_for_transaction_id', $debitTransaction->id)
                ->where('type', 'ai_usage_refund')
                ->lockForUpdate()
                ->first();
            if ($existingRefund) {
                return $existingRefund;
            }

            $refundAmount = (int) $debitTransaction->amount;
            $balanceBefore = (int) $wallet->balance;
            $balanceAfter = $balanceBefore + $refundAmount;

            $withdrawableBefore = (int) ($wallet->withdrawable_balance ?? 0);
            $restoreAmount = $this->walletService->calculateRestorableWithdrawable((int) $debitTransaction->id, $refundAmount);
            $withdrawableAfter = min($balanceAfter, $withdrawableBefore + $restoreAmount);
            $actualRestored = max(0, $withdrawableAfter - $withdrawableBefore);

            $wallet->balance = $balanceAfter;
            $wallet->withdrawable_balance = $withdrawableAfter;
            $wallet->save();

            $refundTx = CoinTransaction::create([
                'wallet_id' => $wallet->id,
                'user_id' => $user->id,
                'type' => 'ai_usage_refund',
                'amount' => $refundAmount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => CoinTransaction::class,
                'reference_id' => $debitTransaction->id,
                'refund_for_transaction_id' => $debitTransaction->id,
                'idempotency_key' => $idempotencyKey,
                'description' => 'Hoàn Coin lỗi AI: ' . mb_substr($reason, 0, 180),
                'created_at' => now(),
            ]);

            if ($actualRestored > 0) {
                $this->walletService->recordRefundRestoreWithdrawable(
                    wallet: $wallet,
                    withdrawableBefore: $withdrawableBefore,
                    restoreAmount: $actualRestored,
                    originalTxId: (int) $debitTransaction->id,
                    refundTx: $refundTx
                );
            }

            return $refundTx;
        });
    }
}
