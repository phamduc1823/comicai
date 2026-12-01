<?php

namespace App\Services;

use App\Exceptions\FaucetDisabledException;
use App\Exceptions\FaucetLimitExceededException;
use App\Exceptions\RefundExceedsOriginalAmountException;
use App\Models\Chapter;
use App\Models\ChapterUnlock;
use App\Models\CoinTransaction;
use App\Models\ComicPurchase;
use App\Models\CreatorWithdrawableLedger;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class WalletService implements WalletServiceInterface
{
    /**
     * Retrieve or lazily create a wallet for the user, granting welcome bonus if eligible.
     */
    public function getOrCreateWallet(User $user): Wallet
    {
        $wallet = Wallet::where('user_id', $user->id)->first();
        if ($wallet) {
            return $wallet;
        }

        try {
            return DB::transaction(function () use ($user) {
                $existing = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
                if ($existing) {
                    return $existing;
                }

                $hasWelcomeTx = CoinTransaction::where('user_id', $user->id)
                    ->where('type', 'welcome_bonus')
                    ->exists();

                $welcomeConfig = $this->getWelcomeBonusConfig();
                $bonus = (! $hasWelcomeTx && $welcomeConfig['enabled']) ? $welcomeConfig['amount'] : 0;

                $wallet = Wallet::create([
                    'user_id' => $user->id,
                    'balance' => $bonus,
                    'withdrawable_balance' => 0,
                ]);

                if ($bonus > 0) {
                    CoinTransaction::create([
                        'user_id' => $user->id,
                        'wallet_id' => $wallet->id,
                        'type' => 'welcome_bonus',
                        'amount' => $bonus,
                        'balance_before' => 0,
                        'balance_after' => $bonus,
                        'description' => "Tặng {$bonus} Coin chào mừng thành viên mới",
                        'idempotency_key' => 'welcome_'.$user->id,
                        'created_at' => now(),
                    ]);
                }

                return $wallet;
            });
        } catch (QueryException $e) {
            $msg = $e->getMessage();
            $isDuplicateWallet = str_contains($msg, 'uk_wallets_user_id')
                || (str_contains($msg, 'wallets') && str_contains($msg, 'user_id') && str_contains($msg, 'UNIQUE'))
                || (str_contains($msg, '1062') && str_contains($msg, 'wallets'));

            if ($isDuplicateWallet) {
                // Re-read wallet created by concurrent winning transaction outside the failed transaction
                $existing = Wallet::where('user_id', $user->id)->first();
                if ($existing) {
                    return $existing;
                }
            }

            // Rethrow original exception if not a duplicate key error on uk_wallets_user_id or if wallet not found
            throw $e;
        }
    }

    /**
     * Get the current coin balance of the user.
     */
    public function getBalance(User $user): int
    {
        $wallet = $this->getOrCreateWallet($user);

        return (int) $wallet->balance;
    }

    /**
     * Grant welcome bonus to a newly registered user (strictly once).
     */
    public function grantWelcomeBonus(User $user): ?CoinTransaction
    {
        $wallet = $this->getOrCreateWallet($user);

        $existingTx = CoinTransaction::where('user_id', $user->id)
            ->where('type', 'welcome_bonus')
            ->first();

        if ($existingTx) {
            return $existingTx;
        }

        $config = $this->getWelcomeBonusConfig();
        if (! $config['enabled'] || $config['amount'] <= 0) {
            return null;
        }

        return DB::transaction(function () use ($user, $config) {
            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->firstOrFail();

            $hasWelcomeTx = CoinTransaction::where('user_id', $user->id)
                ->where('type', 'welcome_bonus')
                ->lockForUpdate()
                ->exists();

            if ($hasWelcomeTx) {
                return CoinTransaction::where('user_id', $user->id)
                    ->where('type', 'welcome_bonus')
                    ->first();
            }

            $bonus = $config['amount'];
            $balanceBefore = (int) $wallet->balance;
            $balanceAfter = $balanceBefore + $bonus;

            $wallet->balance = $balanceAfter;
            $wallet->save();

            return CoinTransaction::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => 'welcome_bonus',
                'amount' => $bonus,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'description' => "Tặng {$bonus} Coin chào mừng thành viên mới",
                'idempotency_key' => 'welcome_'.$user->id,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * Get welcome bonus configuration.
     *
     * @return array{enabled: bool, amount: int, updated_at: ?string}
     */
    public function getWelcomeBonusConfig(): array
    {
        $enabled = (bool) SystemSetting::get('welcome_bonus_enabled', config('vip.welcome_bonus_enabled', true));
        $amount = (int) SystemSetting::get('welcome_bonus_amount', config('vip.welcome_bonus', 50));
        $setting = SystemSetting::where('key', 'welcome_bonus_amount')->first();

        return [
            'enabled' => $enabled,
            'amount' => max(0, $amount),
            'updated_at' => $setting?->updated_at?->toISOString(),
        ];
    }

    /**
     * Update welcome bonus configuration.
     *
     * @return array{enabled: bool, amount: int, updated_at: ?string}
     */
    public function updateWelcomeBonusConfig(bool $enabled, int $amount, ?User $admin = null): array
    {
        if ($amount < 1 || $amount > 1000) {
            abort(422, 'Số Coin thưởng chào mừng phải là số nguyên dương từ 1 đến 1.000 Coin.');
        }

        SystemSetting::set('welcome_bonus_enabled', $enabled, 'boolean', 'Trạng thái bật/tắt thưởng Coin chào mừng thành viên mới');
        $setting = SystemSetting::set('welcome_bonus_amount', $amount, 'integer', 'Số Coin thưởng chào mừng thành viên mới');

        return [
            'enabled' => $enabled,
            'amount' => $amount,
            'updated_at' => $setting->updated_at?->toISOString() ?? now()->toISOString(),
        ];
    }

    /**
     * Get available coin top-up packages.
     *
     * @return array<string, mixed>
     */
    public function getTopUpPackages(): array
    {
        $settings = \App\Models\CoinPaymentSetting::getActive();

        return [
            'rate' => (int) config('coin.rate', 1000),
            'currency' => (string) config('coin.currency', 'VND'),
            'payment_method' => 'bank_transfer_qr',
            'payment_notice' => $settings->payment_notice ?? 'Chuyển khoản chính xác số tiền và nội dung chuyển khoản hiển thị trên màn hình.',
            'bank_info' => [
                'bank_name' => $settings->bank_name,
                'bank_bin' => $settings->bank_bin,
                'account_number' => $settings->account_number,
                'account_name' => $settings->account_name,
                'qr_image_path' => $settings->qr_image_path,
                'qr_expiration_minutes' => $settings->qr_expiration_minutes,
            ],
            'policy' => [
                'version' => $settings->policy_version,
                'content' => $settings->policy_content,
            ],
            'packages' => config('coin.packages', []),
        ];
    }

    /**
     * Credit coins to user wallet for a confirmed bank transfer top-up order.
     */
    public function creditTopUp(User $user, \App\Models\CoinPaymentOrder $order, ?User $admin = null): CoinTransaction
    {
        $wallet = $this->getOrCreateWallet($user);

        $idempotencyKey = 'topup_order_' . $order->order_code;
        $existingTx = CoinTransaction::where('idempotency_key', $idempotencyKey)->first();
        if ($existingTx) {
            return $existingTx;
        }

        return DB::transaction(function () use ($user, $order, $idempotencyKey) {
            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->firstOrFail();

            $existingTx = CoinTransaction::where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();
            if ($existingTx) {
                return $existingTx;
            }

            $amount = (int) $order->coin_amount;
            $balanceBefore = (int) $wallet->balance;
            $balanceAfter = $balanceBefore + $amount;

            $wallet->balance = $balanceAfter;
            $wallet->save();

            return CoinTransaction::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => 'bank_transfer_topup',
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => \App\Models\CoinPaymentOrder::class,
                'reference_id' => $order->id,
                'description' => "Nạp {$amount} Coin qua chuyển khoản ngân hàng (Đơn #{$order->order_code})",
                'idempotency_key' => $idempotencyKey,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * Claim demo coins from faucet (enforces daily limit and feature flag).
     *
     * @deprecated Daily faucet free coins have been removed. Always throws FaucetDisabledException.
     */
    public function claimFaucet(User $user): array
    {
        throw new FaucetDisabledException('Tính năng nhận Coin miễn phí hàng ngày đã ngừng hoạt động.');
    }

    /**
     * Get the remaining faucet claims available for today.
     *
     * @deprecated Daily faucet free coins have been removed. Always returns 0.
     */
    public function getRemainingFaucetCount(User $user): int
    {
        return 0;
    }

    /**
     * Get paginated transaction history ledger for the user.
     */
    public function getTransactions(User $user, int $perPage = 15, ?string $type = null): LengthAwarePaginator
    {
        $query = CoinTransaction::where('user_id', $user->id)->orderBy('id', 'desc');

        if ($type) {
            $query->where('type', $type);
        }

        return $query->paginate($perPage);
    }

    /**
     * Admin manual refund for a chapter unlock transaction with VIP revocation.
     */
    public function refund(int $originalTransactionId, string $reason, ?string $idempotencyKey = null, ?User $admin = null): array
    {
        $result = DB::transaction(function () use ($originalTransactionId, $reason, $idempotencyKey) {
            $originalTx = CoinTransaction::where('id', $originalTransactionId)
                ->lockForUpdate()
                ->first();

            if (! $originalTx) {
                abort(404, 'Không tìm thấy giao dịch gốc.');
            }

            if ($originalTx->type !== 'chapter_unlock' && $originalTx->type !== 'comic_purchase') {
                throw new RefundExceedsOriginalAmountException('Chỉ có thể hoàn tiền cho giao dịch mở khóa VIP.');
            }

            // Check if already refunded (by reference or refund_for_transaction_id)
            $alreadyRefunded = CoinTransaction::where('refund_for_transaction_id', $originalTx->id)
                ->orWhere(function ($q) use ($originalTx) {
                    $q->where('reference_type', CoinTransaction::class)
                        ->where('reference_id', $originalTx->id)
                        ->where('type', 'refund');
                })
                ->exists();

            if ($alreadyRefunded) {
                throw new RefundExceedsOriginalAmountException;
            }

            $userId = (int) $originalTx->user_id;
            $refundAmount = (int) $originalTx->amount;

            $wallet = Wallet::where('user_id', $userId)->lockForUpdate()->firstOrFail();
            $balanceBefore = (int) $wallet->balance;
            $balanceAfter = $balanceBefore + $refundAmount;

            $withdrawableBefore = (int) ($wallet->withdrawable_balance ?? 0);
            $restoreAmount = $this->calculateRestorableWithdrawable((int) $originalTx->id, $refundAmount);
            $withdrawableAfter = min($balanceAfter, $withdrawableBefore + $restoreAmount);
            $actualRestored = max(0, $withdrawableAfter - $withdrawableBefore);

            $wallet->balance = $balanceAfter;
            $wallet->withdrawable_balance = $withdrawableAfter;
            $this->assertWithdrawableInvariant($wallet);
            $wallet->save();

            $refundTx = CoinTransaction::create([
                'user_id' => $userId,
                'wallet_id' => $wallet->id,
                'type' => 'refund',
                'amount' => $refundAmount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference_type' => CoinTransaction::class,
                'reference_id' => $originalTx->id,
                'refund_for_transaction_id' => $originalTx->id,
                'description' => 'Hoàn Coin VIP: '.$reason,
                'idempotency_key' => $idempotencyKey,
                'created_at' => now(),
            ]);

            if ($actualRestored > 0) {
                $this->recordRefundRestoreWithdrawable(
                    wallet: $wallet,
                    withdrawableBefore: $withdrawableBefore,
                    restoreAmount: $actualRestored,
                    originalTxId: (int) $originalTx->id,
                    refundTx: $refundTx
                );
            }

            // Handle comic_purchase revocation
            if ($originalTx->type === 'comic_purchase') {
                $comicPurchase = \App\Models\ComicPurchase::where('transaction_id', $originalTx->id)->first();
                if ($comicPurchase) {
                    $comicPurchase->status = 'revoked';
                    $comicPurchase->revoked_at = now();
                    $comicPurchase->refund_transaction_id = $refundTx->id;
                    $comicPurchase->save();
                }
            }

            $unlock = ChapterUnlock::where('transaction_id', $originalTx->id)->first();
            if (! $unlock && $originalTx->reference_type === Chapter::class) {
                $unlock = ChapterUnlock::where('user_id', $userId)
                    ->where('chapter_id', $originalTx->reference_id)
                    ->first();
            }

            if ($unlock) {
                $unlock->status = 'revoked';
                $unlock->revoked_at = now();
                $unlock->refund_transaction_id = $refundTx->id;
                $unlock->save();
            }

            return [
                'refund_transaction_id' => $refundTx->id,
                'original_transaction_id' => $originalTx->id,
                'refunded_amount' => $refundAmount,
                'user_id' => $userId,
                'chapter_id' => $unlock?->chapter_id,
                'unlock_status' => 'revoked',
            ];
        });

        if (isset($result['user_id'])) {
            $recipient = User::find($result['user_id']);
            if ($recipient) {
                app(\App\Services\NotificationService::class)->notifyWalletRefund(
                    recipient: $recipient,
                    refundAmount: (int) $result['refunded_amount'],
                    reason: (string) $reason,
                    refundTxId: (int) $result['refund_transaction_id'],
                    chapterId: $result['chapter_id'] ? (int) $result['chapter_id'] : null,
                    admin: $admin
                );
            }
        }

        return $result;
    }

    /**
     * Calculate how many coins of a spending debit must be drawn from withdrawable_balance
     * according to the Consumption Waterfall rule (non-withdrawable coins spent first).
     */
    public function calculateSpendingWithdrawableDebit(Wallet $wallet, int $spendAmount): int
    {
        if ($spendAmount <= 0) {
            return 0;
        }

        $balanceBefore = (int) $wallet->balance;
        $withdrawableBefore = max(0, min($balanceBefore, (int) ($wallet->withdrawable_balance ?? 0)));
        $nonWithdrawable = $balanceBefore - $withdrawableBefore;

        return max(0, min($withdrawableBefore, $spendAmount - $nonWithdrawable));
    }

    /**
     * Record a spending_debit entry in creator_withdrawable_ledgers.
     */
    public function recordSpendingWithdrawableDebit(
        Wallet $wallet,
        int $withdrawableBefore,
        int $withdrawableDebit,
        CoinTransaction $tx,
        string $description,
        ?string $idempotencyKey = null
    ): ?CreatorWithdrawableLedger {
        $this->assertWithdrawableInvariant($wallet);

        if ($withdrawableDebit <= 0) {
            return null;
        }

        return CreatorWithdrawableLedger::create([
            'wallet_id' => $wallet->id,
            'user_id' => $wallet->user_id,
            'coin_transaction_id' => $tx->id,
            'type' => CreatorWithdrawableLedger::TYPE_SPENDING_DEBIT,
            'amount' => $withdrawableDebit,
            'withdrawable_before' => $withdrawableBefore,
            'withdrawable_after' => (int) $wallet->withdrawable_balance,
            'reference_type' => CoinTransaction::class,
            'reference_id' => $tx->id,
            'idempotency_key' => $this->prefixIdempotencyKey('cwl_spend_', $idempotencyKey),
            'unique_marker' => 'cwl_spend_tx_' . $tx->id,
            'description' => $description,
            'created_at' => now(),
        ]);
    }

    /**
     * Record an earning_credit entry in creator_withdrawable_ledgers after debt recovery.
     */
    public function recordCreatorEarningWithdrawable(
        Wallet $wallet,
        int $withdrawableBefore,
        int $netCreatorAmount,
        CoinTransaction $creatorTx,
        int $purchaseId,
        string $comicTitle,
        ?string $idempotencyKey = null
    ): ?CreatorWithdrawableLedger {
        $this->assertWithdrawableInvariant($wallet);

        if ($netCreatorAmount <= 0) {
            return null;
        }

        return CreatorWithdrawableLedger::create([
            'wallet_id' => $wallet->id,
            'user_id' => $wallet->user_id,
            'coin_transaction_id' => $creatorTx->id,
            'type' => CreatorWithdrawableLedger::TYPE_EARNING_CREDIT,
            'amount' => $netCreatorAmount,
            'withdrawable_before' => $withdrawableBefore,
            'withdrawable_after' => (int) $wallet->withdrawable_balance,
            'reference_type' => ComicPurchase::class,
            'reference_id' => $purchaseId,
            'idempotency_key' => $this->prefixIdempotencyKey('cwl_rev_', $idempotencyKey),
            'unique_marker' => 'cwl_rev_tx_' . $creatorTx->id,
            'description' => "Ghi nhận doanh thu đủ điều kiện rút: {$comicTitle}",
            'created_at' => now(),
        ]);
    }

    /**
     * Record a clawback_debit entry in creator_withdrawable_ledgers.
     */
    public function recordCreatorClawbackWithdrawable(
        Wallet $wallet,
        int $withdrawableBefore,
        int $withdrawableDebit,
        ?CoinTransaction $creatorTx,
        int $purchaseId,
        string $comicTitle,
        ?string $idempotencyKey = null
    ): ?CreatorWithdrawableLedger {
        $this->assertWithdrawableInvariant($wallet);

        if ($withdrawableDebit <= 0) {
            return null;
        }

        return CreatorWithdrawableLedger::create([
            'wallet_id' => $wallet->id,
            'user_id' => $wallet->user_id,
            'coin_transaction_id' => $creatorTx?->id,
            'type' => CreatorWithdrawableLedger::TYPE_CLAWBACK_DEBIT,
            'amount' => $withdrawableDebit,
            'withdrawable_before' => $withdrawableBefore,
            'withdrawable_after' => (int) $wallet->withdrawable_balance,
            'reference_type' => ComicPurchase::class,
            'reference_id' => $purchaseId,
            'idempotency_key' => $this->prefixIdempotencyKey('cwl_clawback_', $idempotencyKey),
            'unique_marker' => $creatorTx ? 'cwl_clawback_tx_' . $creatorTx->id : null,
            'description' => "Thu hồi số dư đủ điều kiện rút do hoàn tiền VIP: {$comicTitle}",
            'created_at' => now(),
        ]);
    }

    /**
     * Calculate how many withdrawable coins may be restored for a refunded spending transaction.
     */
    public function calculateRestorableWithdrawable(int $originalTxId, int $refundAmount): int
    {
        if ($originalTxId <= 0 || $refundAmount <= 0) {
            return 0;
        }

        $originalDebit = (int) CreatorWithdrawableLedger::where('coin_transaction_id', $originalTxId)
            ->where('type', CreatorWithdrawableLedger::TYPE_SPENDING_DEBIT)
            ->lockForUpdate()
            ->sum('amount');

        if ($originalDebit <= 0) {
            return 0;
        }

        $alreadyRestored = (int) CreatorWithdrawableLedger::where('reference_type', CoinTransaction::class)
            ->where('reference_id', $originalTxId)
            ->where('type', CreatorWithdrawableLedger::TYPE_REFUND_RESTORE)
            ->lockForUpdate()
            ->sum('amount');

        $remainingRestorable = max(0, $originalDebit - $alreadyRestored);

        return min($refundAmount, $remainingRestorable);
    }

    /**
     * Record a refund_restore entry in creator_withdrawable_ledgers.
     */
    public function recordRefundRestoreWithdrawable(
        Wallet $wallet,
        int $withdrawableBefore,
        int $restoreAmount,
        int $originalTxId,
        CoinTransaction $refundTx
    ): ?CreatorWithdrawableLedger {
        $this->assertWithdrawableInvariant($wallet);

        if ($restoreAmount <= 0) {
            return null;
        }

        return CreatorWithdrawableLedger::create([
            'wallet_id' => $wallet->id,
            'user_id' => $wallet->user_id,
            'coin_transaction_id' => $refundTx->id,
            'type' => CreatorWithdrawableLedger::TYPE_REFUND_RESTORE,
            'amount' => $restoreAmount,
            'withdrawable_before' => $withdrawableBefore,
            'withdrawable_after' => (int) $wallet->withdrawable_balance,
            'reference_type' => CoinTransaction::class,
            'reference_id' => $originalTxId,
            'unique_marker' => 'cwl_refund_restore_tx_' . $refundTx->id,
            'description' => "Khôi phục Coin doanh thu từ giao dịch hoàn tiền #{$refundTx->id}",
            'created_at' => now(),
        ]);
    }

    /**
     * Enforce the fundamental accounting invariant: 0 <= withdrawable_balance <= balance.
     */
    protected function assertWithdrawableInvariant(Wallet $wallet): void
    {
        $balance = (int) $wallet->balance;
        $withdrawable = (int) ($wallet->withdrawable_balance ?? 0);

        if ($withdrawable < 0 || $withdrawable > $balance) {
            throw new \LogicException(
                "Vi phạm bất biến tài chính ví #{$wallet->id}: withdrawable_balance ({$withdrawable}) phải nằm trong [0, {$balance}]."
            );
        }
    }

    protected function prefixIdempotencyKey(string $prefix, ?string $key): ?string
    {
        if (! $key) {
            return null;
        }

        $full = $prefix . $key;
        if (strlen($full) <= 64) {
            return $full;
        }

        return $prefix . substr(hash('sha256', $key), 0, 64 - strlen($prefix));
    }
}
