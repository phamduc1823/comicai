<?php

namespace App\Services;

use App\Models\CoinTransaction;
use App\Models\ComicRefund;
use App\Models\ComicRevenueDistribution;
use App\Models\CreatorBankAccount;
use App\Models\CreatorDebtLedger;
use App\Models\CreatorWithdrawableLedger;
use App\Models\CreatorWithdrawalRequest;
use App\Models\CreatorWithdrawalSensitiveAccessLog;
use App\Models\CreatorWithdrawalStatusHistory;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Contracts\CreatorWithdrawalServiceInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CreatorWithdrawalService implements CreatorWithdrawalServiceInterface
{
    protected const PRIVATE_DISK = 'local';

    public function __construct(
        protected ?NotificationService $notificationService = null
    ) {}

    protected function notificationService(): NotificationService
    {
        return $this->notificationService ??= app(NotificationService::class);
    }

    /**
     * Get creator withdrawable balance summary and withdrawal constraints.
     *
     * @return array<string, mixed>
     */
    public function getWithdrawableBalance(User $creator): array
    {
        $this->ensureActiveCreator($creator);

        $exchangeRate = max(1, (int) config('coin.rate', 1000));
        $minVnd = (int) config('coin.withdrawal.min_vnd', 50000);
        $feeVnd = (int) config('coin.withdrawal.fee_vnd', 0);
        $quickAmounts = config('coin.withdrawal.quick_amounts_vnd', [50000, 100000, 200000, 500000]);
        $maxPending = (int) config('coin.withdrawal.max_pending_requests', 3);

        $wallet = Wallet::where('user_id', $creator->id)->first();
        $walletBalance = (int) ($wallet?->balance ?? 0);
        $withdrawableBalance = (int) ($wallet?->withdrawable_balance ?? 0);
        $debtBalance = (int) ($wallet?->debt_balance ?? 0);
        $needsReconciliation = (bool) ($wallet?->needs_withdrawal_reconciliation ?? false);

        $blockReason = null;
        if (! $wallet) {
            $eligibleCoins = 0;
            $blockReason = 'Ví Coin chưa được khởi tạo.';
        } elseif ($needsReconciliation) {
            $eligibleCoins = 0;
            $blockReason = 'Ví của bạn đang cần đối soát thủ công trước khi thực hiện rút tiền.';
        } elseif ($debtBalance > 0) {
            $eligibleCoins = 0;
            $blockReason = 'Bạn đang có công nợ Creator chưa khấu trừ hết, không thể rút tiền.';
        } else {
            $eligibleCoins = max(0, min($walletBalance, $withdrawableBalance));
        }

        $eligibleVnd = $eligibleCoins * $exchangeRate;

        $pendingCoins = (int) CreatorWithdrawalRequest::where('user_id', $creator->id)
            ->where('status', CreatorWithdrawalRequest::STATUS_PENDING)
            ->sum('amount_coin');
        $processingCoins = (int) CreatorWithdrawalRequest::where('user_id', $creator->id)
            ->where('status', CreatorWithdrawalRequest::STATUS_PROCESSING)
            ->sum('amount_coin');
        $paidCoins = (int) CreatorWithdrawalRequest::where('user_id', $creator->id)
            ->where('status', CreatorWithdrawalRequest::STATUS_PAID)
            ->sum('amount_coin');

        $pendingVnd = (int) CreatorWithdrawalRequest::where('user_id', $creator->id)
            ->where('status', CreatorWithdrawalRequest::STATUS_PENDING)
            ->sum('amount_vnd');
        $processingVnd = (int) CreatorWithdrawalRequest::where('user_id', $creator->id)
            ->where('status', CreatorWithdrawalRequest::STATUS_PROCESSING)
            ->sum('amount_vnd');
        $paidVnd = (int) CreatorWithdrawalRequest::where('user_id', $creator->id)
            ->where('status', CreatorWithdrawalRequest::STATUS_PAID)
            ->sum('amount_vnd');

        $activeRequestsCount = CreatorWithdrawalRequest::where('user_id', $creator->id)
            ->whereIn('status', [
                CreatorWithdrawalRequest::STATUS_PENDING,
                CreatorWithdrawalRequest::STATUS_PROCESSING,
            ])
            ->count();

        $canWithdraw = $blockReason === null
            && $eligibleVnd >= $minVnd
            && $activeRequestsCount < $maxPending;

        if ($blockReason === null && $activeRequestsCount >= $maxPending) {
            $blockReason = "Bạn đang có {$activeRequestsCount} yêu cầu rút tiền đang chờ/đang xử lý (tối đa {$maxPending}).";
        } elseif ($blockReason === null && $eligibleVnd < $minVnd) {
            $blockReason = 'Số dư đủ điều kiện rút tối thiểu là ' . number_format($minVnd, 0, ',', '.') . ' VNĐ.';
        }

        $defaultBank = CreatorBankAccount::where('user_id', $creator->id)
            ->where('is_default', true)
            ->first();

        return [
            'wallet_balance_coins' => $walletBalance,
            'withdrawable_balance_coins' => $withdrawableBalance,
            'eligible_coins' => $eligibleCoins,
            'eligible_vnd' => $eligibleVnd,
            'debt_balance_coins' => $debtBalance,
            'needs_withdrawal_reconciliation' => $needsReconciliation,
            'exchange_rate' => $exchangeRate,
            'min_withdrawal_vnd' => $minVnd,
            'fee_vnd' => $feeVnd,
            'quick_amounts_vnd' => $quickAmounts,
            'pending_coins' => $pendingCoins,
            'pending_vnd' => $pendingVnd,
            'processing_coins' => $processingCoins,
            'processing_vnd' => $processingVnd,
            'total_paid_coins' => $paidCoins,
            'total_paid_vnd' => $paidVnd,
            'active_requests_count' => $activeRequestsCount,
            'max_active_requests' => $maxPending,
            'can_withdraw' => $canWithdraw,
            'block_reason' => $blockReason,
            'default_bank_account' => $defaultBank ? $this->formatBankAccountSummary($defaultBank) : null,
        ];
    }

    /**
     * List creator bank accounts (masked account numbers only).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listBankAccounts(User $creator): array
    {
        $this->ensureActiveCreator($creator);

        return CreatorBankAccount::where('user_id', $creator->id)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get()
            ->map(fn (CreatorBankAccount $account) => $this->formatBankAccountSummary($account))
            ->all();
    }

    /**
     * Get single bank account detail owned by creator (includes decrypted account number).
     *
     * @return array<string, mixed>
     */
    public function getBankAccountDetail(User $creator, int $accountId): array
    {
        $this->ensureActiveCreator($creator);

        $account = CreatorBankAccount::where('user_id', $creator->id)
            ->where('id', $accountId)
            ->firstOrFail();

        return $this->formatBankAccountDetail($account);
    }

    /**
     * Create a new encrypted bank account for creator.
     */
    public function createBankAccount(User $creator, array $data, ?UploadedFile $qrImage = null): CreatorBankAccount
    {
        $this->ensureActiveCreator($creator);

        $maxAccounts = (int) config('coin.withdrawal.max_bank_accounts', 5);
        $cleanNumber = $this->normalizeAccountNumber((string) $data['account_number']);
        $last4 = substr($cleanNumber, -4);
        $qrPath = $qrImage ? $this->storePrivateQrImage($qrImage, 'creator_bank_qr/' . $creator->id) : null;

        try {
            return DB::transaction(function () use ($creator, $data, $cleanNumber, $last4, $qrPath, $maxAccounts) {
                // Lock creator's user row to serialize default slot & max account count updates
                User::where('id', $creator->id)->lockForUpdate()->firstOrFail();

                $existingCount = CreatorBankAccount::where('user_id', $creator->id)->count();
                if ($existingCount >= $maxAccounts) {
                    abort(422, "Bạn chỉ có thể lưu tối đa {$maxAccounts} tài khoản ngân hàng.");
                }

                $wantsDefault = (bool) ($data['is_default'] ?? false) || $existingCount === 0;

                if ($wantsDefault) {
                    CreatorBankAccount::where('user_id', $creator->id)
                        ->where('is_default', true)
                        ->update([
                            'is_default' => false,
                            'default_slot' => null,
                        ]);
                }

                return CreatorBankAccount::create([
                    'user_id' => $creator->id,
                    'bank_name' => trim((string) $data['bank_name']),
                    'bank_code' => isset($data['bank_code']) ? strtoupper(trim((string) $data['bank_code'])) : null,
                    'account_holder_name' => strtoupper(trim((string) $data['account_holder_name'])),
                    'account_number_encrypted' => $cleanNumber,
                    'account_number_last4' => $last4,
                    'branch' => isset($data['branch']) && trim((string) $data['branch']) !== '' ? trim((string) $data['branch']) : null,
                    'qr_image_path' => $qrPath,
                    'is_default' => $wantsDefault,
                    'default_slot' => $wantsDefault ? 1 : null,
                ]);
            });
        } catch (\Throwable $e) {
            if ($qrPath) {
                Storage::disk(self::PRIVATE_DISK)->delete($qrPath);
            }
            throw $e;
        }
    }

    /**
     * Update an existing bank account owned by creator (never alters past withdrawal snapshots).
     */
    public function updateBankAccount(
        User $creator,
        int $accountId,
        array $data,
        ?UploadedFile $qrImage = null,
        bool $removeQr = false
    ): CreatorBankAccount {
        $this->ensureActiveCreator($creator);

        $newQrPath = $qrImage ? $this->storePrivateQrImage($qrImage, 'creator_bank_qr/' . $creator->id) : null;
        $oldQrToDelete = null;

        try {
            $updated = DB::transaction(function () use ($creator, $accountId, $data, $newQrPath, $removeQr, &$oldQrToDelete) {
                User::where('id', $creator->id)->lockForUpdate()->firstOrFail();

                $account = CreatorBankAccount::where('user_id', $creator->id)
                    ->where('id', $accountId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (array_key_exists('bank_name', $data)) {
                    $account->bank_name = trim((string) $data['bank_name']);
                }
                if (array_key_exists('bank_code', $data)) {
                    $account->bank_code = $data['bank_code'] !== null && trim((string) $data['bank_code']) !== ''
                        ? strtoupper(trim((string) $data['bank_code']))
                        : null;
                }
                if (array_key_exists('account_holder_name', $data)) {
                    $account->account_holder_name = strtoupper(trim((string) $data['account_holder_name']));
                }
                if (! empty($data['account_number'])) {
                    $cleanNumber = $this->normalizeAccountNumber((string) $data['account_number']);
                    $account->account_number_encrypted = $cleanNumber;
                    $account->account_number_last4 = substr($cleanNumber, -4);
                }
                if (array_key_exists('branch', $data)) {
                    $account->branch = $data['branch'] !== null && trim((string) $data['branch']) !== ''
                        ? trim((string) $data['branch'])
                        : null;
                }

                if ($newQrPath !== null) {
                    $oldQrToDelete = $account->qr_image_path;
                    $account->qr_image_path = $newQrPath;
                } elseif ($removeQr && $account->qr_image_path) {
                    $oldQrToDelete = $account->qr_image_path;
                    $account->qr_image_path = null;
                }

                if (array_key_exists('is_default', $data)) {
                    $wantsDefault = (bool) $data['is_default'];
                    if ($wantsDefault && ! $account->is_default) {
                        CreatorBankAccount::where('user_id', $creator->id)
                            ->where('id', '!=', $account->id)
                            ->where('is_default', true)
                            ->update([
                                'is_default' => false,
                                'default_slot' => null,
                            ]);
                        $account->is_default = true;
                        $account->default_slot = 1;
                    } elseif (! $wantsDefault && $account->is_default) {
                        $account->is_default = false;
                        $account->default_slot = null;
                    }
                }

                $account->save();

                return $account;
            });

            if ($oldQrToDelete) {
                $this->deleteQrIfUnreferenced($oldQrToDelete);
            }

            return $updated;
        } catch (\Throwable $e) {
            if ($newQrPath) {
                Storage::disk(self::PRIVATE_DISK)->delete($newQrPath);
            }
            throw $e;
        }
    }

    /**
     * Set a bank account as the creator's single default account.
     */
    public function setDefaultBankAccount(User $creator, int $accountId): CreatorBankAccount
    {
        $this->ensureActiveCreator($creator);

        return DB::transaction(function () use ($creator, $accountId) {
            User::where('id', $creator->id)->lockForUpdate()->firstOrFail();

            $account = CreatorBankAccount::where('user_id', $creator->id)
                ->where('id', $accountId)
                ->lockForUpdate()
                ->firstOrFail();

            CreatorBankAccount::where('user_id', $creator->id)
                ->where('id', '!=', $account->id)
                ->where('is_default', true)
                ->update([
                    'is_default' => false,
                    'default_slot' => null,
                ]);

            $account->is_default = true;
            $account->default_slot = 1;
            $account->save();

            return $account;
        });
    }

    /**
     * Delete a bank account owned by creator (preserves withdrawal request snapshots).
     */
    public function deleteBankAccount(User $creator, int $accountId): void
    {
        $this->ensureActiveCreator($creator);

        $qrToDelete = null;

        DB::transaction(function () use ($creator, $accountId, &$qrToDelete) {
            User::where('id', $creator->id)->lockForUpdate()->firstOrFail();

            $account = CreatorBankAccount::where('user_id', $creator->id)
                ->where('id', $accountId)
                ->lockForUpdate()
                ->firstOrFail();

            $qrToDelete = $account->qr_image_path;
            $account->delete();
        });

        if ($qrToDelete) {
            $this->deleteQrIfUnreferenced($qrToDelete);
        }
    }

    /**
     * Resolve private storage path for bank account QR image owned by creator.
     */
    public function getBankAccountQrPath(User $creator, int $accountId): string
    {
        $this->ensureActiveCreator($creator);

        $account = CreatorBankAccount::where('user_id', $creator->id)
            ->where('id', $accountId)
            ->firstOrFail();

        if (! $account->qr_image_path || ! Storage::disk(self::PRIVATE_DISK)->exists($account->qr_image_path)) {
            abort(404, 'Không tìm thấy ảnh QR ngân hàng.');
        }

        return Storage::disk(self::PRIVATE_DISK)->path($account->qr_image_path);
    }

    /**
     * Create a creator withdrawal request with atomic balance hold and bank snapshot.
     */
    public function createWithdrawalRequest(
        User $creator,
        array $data,
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest {
        $this->ensureActiveCreator($creator);

        $exchangeRate = max(1, (int) config('coin.rate', 1000));
        $minVnd = (int) config('coin.withdrawal.min_vnd', 50000);
        $feeVnd = (int) config('coin.withdrawal.fee_vnd', 0);
        $maxPending = (int) config('coin.withdrawal.max_pending_requests', 3);

        $amountVnd = (int) ($data['amount_vnd'] ?? 0);
        if ($amountVnd < $minVnd) {
            abort(422, 'Số tiền rút tối thiểu là ' . number_format($minVnd, 0, ',', '.') . ' VNĐ.');
        }

        if ($amountVnd % $exchangeRate !== 0) {
            abort(422, 'Số tiền rút phải là bội số của ' . number_format($exchangeRate, 0, ',', '.') . ' VNĐ.');
        }

        // Backend strictly derives amount_coin from authoritative config('coin.rate')
        $amountCoin = intdiv($amountVnd, $exchangeRate);
        $netAmountVnd = max(0, $amountVnd - $feeVnd);
        $bankAccountId = (int) ($data['bank_account_id'] ?? 0);
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;

        $normalizedKey = $idempotencyKey ? substr(trim($idempotencyKey), 0, 64) : null;
        $payloadHash = hash('sha256', json_encode([
            'amount_vnd' => $amountVnd,
            'bank_account_id' => $bankAccountId,
            'note' => $note,
        ]));

        if ($normalizedKey) {
            $existing = CreatorWithdrawalRequest::where('user_id', $creator->id)
                ->where('idempotency_key', $normalizedKey)
                ->first();

            if ($existing) {
                $recordedHash = $existing->metadata['payload_hash'] ?? null;
                if ($recordedHash && $recordedHash !== $payloadHash) {
                    abort(422, 'Idempotency key đã được sử dụng cho một yêu cầu rút tiền khác.');
                }

                return $existing;
            }
        }

        $snapshotQrPath = null;

        try {
            return DB::transaction(function () use (
                $creator,
                $amountVnd,
                $amountCoin,
                $exchangeRate,
                $feeVnd,
                $netAmountVnd,
                $bankAccountId,
                $note,
                $normalizedKey,
                $payloadHash,
                $maxPending,
                &$snapshotQrPath
            ) {
                // 1. Lock user wallet first
                $wallet = Wallet::where('user_id', $creator->id)->lockForUpdate()->first();
                if (! $wallet) {
                    abort(422, 'Ví Coin chưa được khởi tạo.');
                }

                // 2. Re-check idempotency inside transaction lock
                if ($normalizedKey) {
                    $existing = CreatorWithdrawalRequest::where('user_id', $creator->id)
                        ->where('idempotency_key', $normalizedKey)
                        ->lockForUpdate()
                        ->first();

                    if ($existing) {
                        $recordedHash = $existing->metadata['payload_hash'] ?? null;
                        if ($recordedHash && $recordedHash !== $payloadHash) {
                            abort(422, 'Idempotency key đã được sử dụng cho một yêu cầu rút tiền khác.');
                        }

                        return $existing;
                    }
                }

                // 3. Financial eligibility checks
                if ((bool) $wallet->needs_withdrawal_reconciliation) {
                    abort(422, 'Ví của bạn đang tạm khóa rút tiền để chờ đối soát thủ công.');
                }

                if ((int) ($wallet->debt_balance ?? 0) > 0) {
                    abort(422, 'Ví của bạn đang có công nợ chưa thanh toán, không thể tạo yêu cầu rút tiền.');
                }

                $activeCount = CreatorWithdrawalRequest::where('user_id', $creator->id)
                    ->whereIn('status', [
                        CreatorWithdrawalRequest::STATUS_PENDING,
                        CreatorWithdrawalRequest::STATUS_PROCESSING,
                    ])
                    ->lockForUpdate()
                    ->count();

                if ($activeCount >= $maxPending) {
                    abort(422, "Bạn đã đạt giới hạn {$maxPending} yêu cầu rút tiền đang chờ/đang xử lý.");
                }

                $balanceBefore = (int) $wallet->balance;
                $withdrawableBefore = (int) $wallet->withdrawable_balance;
                $eligibleCoins = max(0, min($balanceBefore, $withdrawableBefore));

                if ($amountCoin > $eligibleCoins) {
                    abort(422, 'Số dư đủ điều kiện rút không đủ cho số tiền đã chọn.');
                }

                // 4. Verify & lock bank account ownership so QR/details cannot mutate mid-snapshot
                $bankAccount = CreatorBankAccount::where('id', $bankAccountId)
                    ->where('user_id', $creator->id)
                    ->lockForUpdate()
                    ->first();

                if (! $bankAccount) {
                    abort(404, 'Không tìm thấy tài khoản ngân hàng hợp lệ.');
                }

                // 5. Generate unique withdrawal code and deduct wallet atomically
                $withdrawalCode = $this->generateUniqueWithdrawalCode();

                $balanceAfter = $balanceBefore - $amountCoin;
                $withdrawableAfter = $withdrawableBefore - $amountCoin;

                if ($withdrawableAfter < 0 || $withdrawableAfter > $balanceAfter) {
                    throw new \LogicException('Vi phạm bất biến số dư khi giữ chỗ rút tiền.');
                }

                $wallet->balance = $balanceAfter;
                $wallet->withdrawable_balance = $withdrawableAfter;
                $wallet->save();

                // 6. Create immutable CoinTransaction (withdrawal_hold)
                $holdTxKey = $normalizedKey
                    ? $this->prefixIdempotencyKey('wr_hold_', $normalizedKey)
                    : 'wr_hold_' . $withdrawalCode;

                $holdTx = CoinTransaction::create([
                    'wallet_id' => $wallet->id,
                    'user_id' => $creator->id,
                    'type' => 'withdrawal_hold',
                    'amount' => $amountCoin,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'reference_type' => CreatorBankAccount::class,
                    'reference_id' => $bankAccount->id,
                    'idempotency_key' => $holdTxKey,
                    'payload_hash' => $payloadHash,
                    'description' => "Giữ chỗ rút " . number_format($amountVnd, 0, ',', '.') . " VNĐ ({$withdrawalCode})",
                    'created_at' => now(),
                ]);

                // 7. Copy QR image snapshot to immutable private path if present
                if ($bankAccount->qr_image_path && Storage::disk(self::PRIVATE_DISK)->exists($bankAccount->qr_image_path)) {
                    $ext = pathinfo($bankAccount->qr_image_path, PATHINFO_EXTENSION) ?: 'png';
                    $snapshotQrPath = "creator_withdrawal_qr/{$creator->id}/{$withdrawalCode}.{$ext}";
                    if (! Storage::disk(self::PRIVATE_DISK)->copy($bankAccount->qr_image_path, $snapshotQrPath)) {
                        throw new \RuntimeException('Không thể sao chép ảnh QR sang snapshot yêu cầu rút tiền.');
                    }
                }

                // 8. Create withdrawal request with immutable encrypted bank snapshot
                $withdrawal = CreatorWithdrawalRequest::create([
                    'withdrawal_code' => $withdrawalCode,
                    'user_id' => $creator->id,
                    'wallet_id' => $wallet->id,
                    'bank_account_id' => $bankAccount->id,
                    'bank_name' => $bankAccount->bank_name,
                    'bank_code' => $bankAccount->bank_code,
                    'account_holder_name' => $bankAccount->account_holder_name,
                    'account_number_encrypted' => $bankAccount->account_number_encrypted,
                    'account_number_last4' => $bankAccount->account_number_last4,
                    'branch' => $bankAccount->branch,
                    'qr_image_path' => $snapshotQrPath,
                    'amount_vnd' => $amountVnd,
                    'amount_coin' => $amountCoin,
                    'exchange_rate' => $exchangeRate,
                    'fee_vnd' => $feeVnd,
                    'net_amount_vnd' => $netAmountVnd,
                    'status' => CreatorWithdrawalRequest::STATUS_PENDING,
                    'idempotency_key' => $normalizedKey,
                    'hold_transaction_id' => $holdTx->id,
                    'reason' => $note,
                    'metadata' => [
                        'payload_hash' => $payloadHash,
                        'bank_last4' => $bankAccount->account_number_last4,
                    ],
                ]);

                // 9. Record withdrawable ledger (withdrawal_hold)
                CreatorWithdrawableLedger::create([
                    'wallet_id' => $wallet->id,
                    'user_id' => $creator->id,
                    'coin_transaction_id' => $holdTx->id,
                    'type' => CreatorWithdrawableLedger::TYPE_WITHDRAWAL_HOLD,
                    'amount' => $amountCoin,
                    'withdrawable_before' => $withdrawableBefore,
                    'withdrawable_after' => $withdrawableAfter,
                    'reference_type' => CreatorWithdrawalRequest::class,
                    'reference_id' => $withdrawal->id,
                    'idempotency_key' => $normalizedKey ? $this->prefixIdempotencyKey('cwl_hold_', $normalizedKey) : null,
                    'unique_marker' => 'cwl_hold_wr_' . $withdrawal->id,
                    'metadata' => [
                        'withdrawal_code' => $withdrawalCode,
                        'amount_vnd' => $amountVnd,
                    ],
                    'description' => "Giữ chỗ rút tiền về ngân hàng ({$withdrawalCode})",
                    'created_at' => now(),
                ]);

                // 10. Record immutable status history
                CreatorWithdrawalStatusHistory::create([
                    'withdrawal_request_id' => $withdrawal->id,
                    'old_status' => null,
                    'new_status' => CreatorWithdrawalRequest::STATUS_PENDING,
                    'actor_id' => $creator->id,
                    'actor_role' => 'creator',
                    'reason' => $note,
                    'metadata' => [
                        'amount_vnd' => $amountVnd,
                        'amount_coin' => $amountCoin,
                        'bank_name' => $bankAccount->bank_name,
                        'bank_last4' => $bankAccount->account_number_last4,
                    ],
                    'created_at' => now(),
                ]);

                DB::afterCommit(function () use ($withdrawal, $creator) {
                    $this->notificationService()->notifyWithdrawalCreated($withdrawal, $creator);
                });

                return $withdrawal;
            });
        } catch (QueryException $e) {
            if ($snapshotQrPath) {
                Storage::disk(self::PRIVATE_DISK)->delete($snapshotQrPath);
            }

            if ($normalizedKey && $this->isDuplicateIdempotencyViolation($e)) {
                $existing = CreatorWithdrawalRequest::where('user_id', $creator->id)
                    ->where('idempotency_key', $normalizedKey)
                    ->first();

                if ($existing) {
                    $recordedHash = $existing->metadata['payload_hash'] ?? null;
                    if ($recordedHash && $recordedHash !== $payloadHash) {
                        abort(422, 'Idempotency key đã được sử dụng cho một yêu cầu rút tiền khác.');
                    }

                    return $existing;
                }
            }

            throw $e;
        } catch (\Throwable $e) {
            if ($snapshotQrPath) {
                Storage::disk(self::PRIVATE_DISK)->delete($snapshotQrPath);
            }
            throw $e;
        }
    }

    /**
     * List creator's own withdrawal requests (paginated, masked bank info).
     */
    public function listWithdrawalRequests(User $creator, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $this->ensureActiveCreator($creator);

        $query = CreatorWithdrawalRequest::where('user_id', $creator->id)
            ->orderByDesc('id');

        if (! empty($filters['status']) && in_array($filters['status'], CreatorWithdrawalRequest::STATUSES, true)) {
            $query->where('status', $filters['status']);
        }

        $paginator = $query->paginate(min(max($perPage, 1), 100));
        $paginator->getCollection()->transform(fn (CreatorWithdrawalRequest $req) => $this->formatWithdrawalSummary($req));

        return $paginator;
    }

    /**
     * Get detailed creator withdrawal request with status timeline and decrypted snapshot.
     *
     * @return array<string, mixed>
     */
    public function getWithdrawalRequestDetail(User $creator, int $requestId): array
    {
        $this->ensureActiveCreator($creator);

        $withdrawal = CreatorWithdrawalRequest::with('statusHistories')
            ->where('user_id', $creator->id)
            ->where('id', $requestId)
            ->firstOrFail();

        return $this->formatWithdrawalDetail($withdrawal);
    }

    /**
     * Cancel a pending withdrawal request owned by creator and refund held coins.
     */
    public function cancelWithdrawalRequest(User $creator, int $requestId, ?string $reason = null): CreatorWithdrawalRequest
    {
        $this->ensureActiveCreator($creator);

        $cleanReason = $reason !== null && trim($reason) !== ''
            ? trim($reason)
            : 'Creator chủ động hủy yêu cầu rút tiền.';

        return DB::transaction(function () use ($creator, $requestId, $cleanReason) {
            // Deterministic lock ordering: lock Wallet first, then CreatorWithdrawalRequest
            $wallet = Wallet::where('user_id', $creator->id)->lockForUpdate()->first();

            $withdrawal = CreatorWithdrawalRequest::where('id', $requestId)
                ->where('user_id', $creator->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $wallet) {
                abort(422, 'Ví Coin chưa được khởi tạo.');
            }

            if (! $withdrawal->canBeCancelledByCreator()) {
                abort(422, 'Chỉ có thể hủy yêu cầu khi đang ở trạng thái chờ tiếp nhận (pending).');
            }

            if ($withdrawal->refund_transaction_id !== null) {
                abort(422, 'Yêu cầu rút tiền này đã được hoàn trả Coin trước đó.');
            }

            $amountCoin = (int) $withdrawal->amount_coin;

            $refundTx = $this->refundHeldCoinsForWithdrawal(
                wallet: $wallet,
                withdrawal: $withdrawal,
                txDescription: "Hoàn lại {$withdrawal->amount_coin} Coin do hủy yêu cầu rút tiền ({$withdrawal->withdrawal_code})",
                ledgerDescription: "Hoàn trả Coin giữ chỗ do Creator hủy yêu cầu ({$withdrawal->withdrawal_code})"
            );

            $withdrawal->status = CreatorWithdrawalRequest::STATUS_CANCELLED;
            $withdrawal->cancelled_at = now();
            $withdrawal->refund_transaction_id = $refundTx->id;
            $withdrawal->reason = $cleanReason;
            $withdrawal->save();

            CreatorWithdrawalStatusHistory::create([
                'withdrawal_request_id' => $withdrawal->id,
                'old_status' => CreatorWithdrawalRequest::STATUS_PENDING,
                'new_status' => CreatorWithdrawalRequest::STATUS_CANCELLED,
                'actor_id' => $creator->id,
                'actor_role' => 'creator',
                'reason' => $cleanReason,
                'metadata' => [
                    'refunded_coin' => (int) $withdrawal->amount_coin,
                    'refund_transaction_id' => $refundTx->id,
                ],
                'created_at' => now(),
            ]);

            DB::afterCommit(function () use ($withdrawal, $creator) {
                $this->notificationService()->notifyWithdrawalCancelled($withdrawal, $creator);
            });

            return $withdrawal;
        });
    }

    /**
     * Resolve private storage path for withdrawal snapshot QR image owned by creator.
     */
    public function getWithdrawalQrPath(User $creator, int $requestId): string
    {
        $this->ensureActiveCreator($creator);

        $withdrawal = CreatorWithdrawalRequest::where('user_id', $creator->id)
            ->where('id', $requestId)
            ->firstOrFail();

        if (! $withdrawal->qr_image_path || ! Storage::disk(self::PRIVATE_DISK)->exists($withdrawal->qr_image_path)) {
            abort(404, 'Không tìm thấy ảnh QR của yêu cầu rút tiền.');
        }

        return Storage::disk(self::PRIVATE_DISK)->path($withdrawal->qr_image_path);
    }

    /**
     * Admin: list all withdrawal requests with filtering, search, pagination and status stats.
     *
     * @return array{paginator: LengthAwarePaginator, stats: array<string, int>}
     */
    public function listAdminWithdrawals(User $admin, array $filters = [], int $perPage = 20): array
    {
        $this->ensureActiveAdmin($admin);
        Gate::forUser($admin)->authorize('viewAny', CreatorWithdrawalRequest::class);

        $query = CreatorWithdrawalRequest::query()
            ->with([
                'user:id,name,email',
                'processor:id,name,email',
                'payer:id,name,email',
                'rejecter:id,name,email',
                'failer:id,name,email',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['status']) && in_array($filters['status'], CreatorWithdrawalRequest::STATUSES, true)) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['creator_id'])) {
            $query->where('user_id', (int) $filters['creator_id']);
        }

        if (! empty($filters['q'])) {
            $search = trim((string) $filters['q']);
            $query->where(function ($q) use ($search) {
                $q->where('withdrawal_code', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($u) use ($search) {
                        $u->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['start_date'])->startOfDay());
        }
        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['end_date'])->endOfDay());
        }

        $paginator = $query->paginate(min(max($perPage, 1), 100));
        $paginator->getCollection()->transform(fn (CreatorWithdrawalRequest $req) => $this->formatAdminWithdrawalSummary($req));

        $statusCounts = CreatorWithdrawalRequest::query()
            ->selectRaw('status, COUNT(*) as total_count, COALESCE(SUM(amount_vnd), 0) as total_vnd')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $stats = [
            'total_requests' => (int) $statusCounts->sum('total_count'),
            'total_requested_amount_vnd' => (int) $statusCounts->sum('total_vnd'),
            'pending_count' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_PENDING]->total_count ?? 0),
            'pending_amount_vnd' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_PENDING]->total_vnd ?? 0),
            'processing_count' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_PROCESSING]->total_count ?? 0),
            'processing_amount_vnd' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_PROCESSING]->total_vnd ?? 0),
            'paid_count' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_PAID]->total_count ?? 0),
            'paid_amount_vnd' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_PAID]->total_vnd ?? 0),
            'rejected_count' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_REJECTED]->total_count ?? 0),
            'rejected_amount_vnd' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_REJECTED]->total_vnd ?? 0),
            'cancelled_count' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_CANCELLED]->total_count ?? 0),
            'cancelled_amount_vnd' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_CANCELLED]->total_vnd ?? 0),
            'failed_count' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_FAILED]->total_count ?? 0),
            'failed_amount_vnd' => (int) ($statusCounts[CreatorWithdrawalRequest::STATUS_FAILED]->total_vnd ?? 0),
        ];

        return [
            'paginator' => $paginator,
            'stats' => $stats,
        ];
    }

    /**
     * Admin: get withdrawal request detail (bank account remains masked by default).
     *
     * @return array<string, mixed>
     */
    public function getAdminWithdrawalDetail(User $admin, int $requestId): array
    {
        $this->ensureActiveAdmin($admin);

        $withdrawal = CreatorWithdrawalRequest::with([
            'user:id,name,email',
            'user.wallet:id,user_id,balance,withdrawable_balance,debt_balance,needs_withdrawal_reconciliation,reconciliation_reason',
            'processor:id,name,email',
            'payer:id,name,email',
            'rejecter:id,name,email',
            'failer:id,name,email',
            'statusHistories.actor:id,name,role',
            'sensitiveAccessLogs.actor:id,name,role',
        ])->findOrFail($requestId);

        Gate::forUser($admin)->authorize('view', $withdrawal);

        return $this->formatAdminWithdrawalDetail($withdrawal, $admin);
    }

    /**
     * Admin: explicitly reveal decrypted bank account number with dedicated append-only sensitive audit log.
     *
     * @return array<string, mixed>
     */
    public function revealAdminBankAccountNumber(
        User $admin,
        int $requestId,
        string $reason,
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): array {
        $this->ensureActiveAdmin($admin);

        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            abort(422, 'Lý do xem số tài khoản ngân hàng phải có ít nhất 5 ký tự.');
        }

        return DB::transaction(function () use ($admin, $requestId, $cleanReason, $ipAddress, $userAgent) {
            $withdrawal = CreatorWithdrawalRequest::where('id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($admin)->authorize('revealBankAccount', $withdrawal);

            $audit = CreatorWithdrawalSensitiveAccessLog::create([
                'withdrawal_request_id' => $withdrawal->id,
                'actor_id' => $admin->id,
                'actor_role' => (string) $admin->role,
                'action' => CreatorWithdrawalSensitiveAccessLog::ACTION_REVEAL_BANK_ACCOUNT,
                'reason' => $cleanReason,
                'ip_address' => $ipAddress ? substr(trim($ipAddress), 0, 45) : null,
                'user_agent' => $userAgent ? substr(trim($userAgent), 0, 512) : null,
                'metadata' => [
                    'withdrawal_code' => (string) $withdrawal->withdrawal_code,
                    'bank_name' => (string) $withdrawal->bank_name,
                    'bank_last4' => (string) $withdrawal->account_number_last4,
                    'status_at_access' => (string) $withdrawal->status,
                ],
                'created_at' => now(),
            ]);

            Log::info('Admin revealed creator withdrawal bank account number', [
                'audit_id' => (int) $audit->id,
                'admin_id' => (int) $admin->id,
                'withdrawal_request_id' => (int) $withdrawal->id,
                'withdrawal_code' => (string) $withdrawal->withdrawal_code,
                'bank_last4' => (string) $withdrawal->account_number_last4,
            ]);

            $decryptedAccountNumber = (string) $withdrawal->account_number_encrypted;

            return [
                'withdrawal_id' => (int) $withdrawal->id,
                'withdrawal_code' => (string) $withdrawal->withdrawal_code,
                'bank_name' => (string) $withdrawal->bank_name,
                'account_holder_name' => (string) $withdrawal->account_holder_name,
                'account_number' => $decryptedAccountNumber,
                'account_number_masked' => $withdrawal->getMaskedAccountNumber(),
                'branch' => $withdrawal->branch,
                'audit_log_id' => (int) $audit->id,
            ];
        });
    }

    /**
     * Admin: resolve private storage path for withdrawal snapshot QR image.
     */
    public function getAdminWithdrawalQrPath(User $admin, int $requestId): string
    {
        $this->ensureActiveAdmin($admin);

        $withdrawal = CreatorWithdrawalRequest::findOrFail($requestId);
        Gate::forUser($admin)->authorize('viewQr', $withdrawal);

        if (! $withdrawal->qr_image_path || ! Storage::disk(self::PRIVATE_DISK)->exists($withdrawal->qr_image_path)) {
            abort(404, 'Không tìm thấy ảnh QR của yêu cầu rút tiền.');
        }

        return Storage::disk(self::PRIVATE_DISK)->path($withdrawal->qr_image_path);
    }

    /**
     * Admin: transition withdrawal request pending -> processing without altering balances.
     */
    public function startProcessing(User $admin, int $requestId, ?string $idempotencyKey = null): CreatorWithdrawalRequest
    {
        $this->ensureActiveAdmin($admin);
        $normalizedKey = $this->normalizeIdempotencyKey($idempotencyKey);

        return DB::transaction(function () use ($admin, $requestId, $normalizedKey) {
            $withdrawal = CreatorWithdrawalRequest::where('id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($admin)->authorize('manage', $withdrawal);

            if ($withdrawal->status === CreatorWithdrawalRequest::STATUS_PROCESSING) {
                $recordedKey = $withdrawal->metadata['start_processing_idempotency_key'] ?? null;
                if ($normalizedKey && $recordedKey === $normalizedKey && (int) $withdrawal->processed_by === (int) $admin->id) {
                    return $withdrawal;
                }

                abort(422, 'Yêu cầu rút tiền này đang được xử lý.');
            }

            if ($withdrawal->status !== CreatorWithdrawalRequest::STATUS_PENDING) {
                abort(422, "Không thể bắt đầu xử lý yêu cầu đang ở trạng thái '{$withdrawal->status}'.");
            }

            $meta = is_array($withdrawal->metadata) ? $withdrawal->metadata : [];
            if ($normalizedKey) {
                $meta['start_processing_idempotency_key'] = $normalizedKey;
            }

            $withdrawal->status = CreatorWithdrawalRequest::STATUS_PROCESSING;
            $withdrawal->processed_by = $admin->id;
            $withdrawal->processed_at = now();
            $withdrawal->metadata = $meta;
            $withdrawal->save();

            CreatorWithdrawalStatusHistory::create([
                'withdrawal_request_id' => $withdrawal->id,
                'old_status' => CreatorWithdrawalRequest::STATUS_PENDING,
                'new_status' => CreatorWithdrawalRequest::STATUS_PROCESSING,
                'actor_id' => $admin->id,
                'actor_role' => 'admin',
                'reason' => 'Admin tiếp nhận và bắt đầu xử lý chuyển khoản',
                'metadata' => [
                    'admin_name' => $admin->name,
                    'processed_at' => $withdrawal->processed_at?->toISOString(),
                ],
                'created_at' => now(),
            ]);

            DB::afterCommit(function () use ($withdrawal) {
                $this->notificationService()->notifyWithdrawalProcessing($withdrawal);
            });

            return $withdrawal;
        });
    }

    /**
     * Admin: confirm bank transfer succeeded (processing -> paid) without deducting coins again.
     */
    public function confirmPaid(
        User $admin,
        int $requestId,
        ?string $bankTransactionReference = null,
        ?string $note = null,
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest {
        $this->ensureActiveAdmin($admin);
        $normalizedKey = $this->normalizeIdempotencyKey($idempotencyKey);
        $cleanRef = $bankTransactionReference !== null && trim($bankTransactionReference) !== ''
            ? trim($bankTransactionReference)
            : null;
        $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : null;

        return DB::transaction(function () use ($admin, $requestId, $cleanRef, $cleanNote, $normalizedKey) {
            $withdrawal = CreatorWithdrawalRequest::where('id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($admin)->authorize('manage', $withdrawal);

            if ($withdrawal->status === CreatorWithdrawalRequest::STATUS_PAID) {
                $recordedKey = $withdrawal->metadata['confirm_paid_idempotency_key'] ?? null;
                if ($normalizedKey && $recordedKey === $normalizedKey) {
                    return $withdrawal;
                }

                abort(422, 'Yêu cầu rút tiền này đã được xác nhận thanh toán trước đó.');
            }

            if ($withdrawal->status !== CreatorWithdrawalRequest::STATUS_PROCESSING) {
                abort(422, 'Chỉ có thể xác nhận đã chuyển tiền khi yêu cầu đang ở trạng thái processing.');
            }

            if ($cleanRef !== null) {
                $duplicateRef = CreatorWithdrawalRequest::where('bank_transaction_reference', $cleanRef)
                    ->where('id', '!=', $withdrawal->id)
                    ->where('status', CreatorWithdrawalRequest::STATUS_PAID)
                    ->exists();

                if ($duplicateRef) {
                    abort(422, "Mã giao dịch ngân hàng '{$cleanRef}' đã được sử dụng cho một yêu cầu rút tiền khác.");
                }
            }

            $meta = is_array($withdrawal->metadata) ? $withdrawal->metadata : [];
            if ($normalizedKey) {
                $meta['confirm_paid_idempotency_key'] = $normalizedKey;
            }
            if ($cleanNote !== null) {
                $meta['paid_note'] = $cleanNote;
            }

            $withdrawal->status = CreatorWithdrawalRequest::STATUS_PAID;
            $withdrawal->paid_by = $admin->id;
            $withdrawal->paid_at = now();
            $withdrawal->bank_transaction_reference = $cleanRef;
            if ($cleanNote !== null) {
                $withdrawal->reason = $cleanNote;
            }
            $withdrawal->metadata = $meta;
            $withdrawal->save();

            CreatorWithdrawalStatusHistory::create([
                'withdrawal_request_id' => $withdrawal->id,
                'old_status' => CreatorWithdrawalRequest::STATUS_PROCESSING,
                'new_status' => CreatorWithdrawalRequest::STATUS_PAID,
                'actor_id' => $admin->id,
                'actor_role' => 'admin',
                'reason' => $cleanNote ?: 'Admin xác nhận đã chuyển khoản ngân hàng thành công',
                'metadata' => [
                    'admin_name' => $admin->name,
                    'bank_transaction_reference' => $cleanRef,
                    'paid_at' => $withdrawal->paid_at?->toISOString(),
                    'settled_coin' => (int) $withdrawal->amount_coin,
                ],
                'created_at' => now(),
            ]);

            DB::afterCommit(function () use ($withdrawal) {
                $this->notificationService()->notifyWithdrawalPaid($withdrawal);
            });

            return $withdrawal;
        });
    }

    /**
     * Admin: reject a pending withdrawal request (pending -> rejected) and refund held coins atomically.
     */
    public function rejectWithdrawal(
        User $admin,
        int $requestId,
        string $reason,
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest {
        $this->ensureActiveAdmin($admin);

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            abort(422, 'Vui lòng nhập lý do từ chối yêu cầu rút tiền.');
        }

        $normalizedKey = $this->normalizeIdempotencyKey($idempotencyKey);
        $preCheck = CreatorWithdrawalRequest::select(['id', 'user_id'])->findOrFail($requestId);

        return DB::transaction(function () use ($admin, $requestId, $preCheck, $cleanReason, $normalizedKey) {
            // Mandatory lock ordering: Wallet -> CreatorWithdrawalRequest
            $wallet = Wallet::where('user_id', $preCheck->user_id)->lockForUpdate()->firstOrFail();

            $withdrawal = CreatorWithdrawalRequest::where('id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($admin)->authorize('manage', $withdrawal);

            if ($withdrawal->status === CreatorWithdrawalRequest::STATUS_REJECTED) {
                $recordedKey = $withdrawal->metadata['reject_idempotency_key'] ?? null;
                if ($normalizedKey && $recordedKey === $normalizedKey) {
                    return $withdrawal;
                }

                abort(422, 'Yêu cầu rút tiền này đã bị từ chối trước đó.');
            }

            if ($withdrawal->status !== CreatorWithdrawalRequest::STATUS_PENDING) {
                abort(422, 'Chỉ có thể từ chối yêu cầu rút tiền khi đang ở trạng thái pending.');
            }

            if ($withdrawal->refund_transaction_id !== null) {
                abort(422, 'Yêu cầu rút tiền này đã được hoàn trả Coin trước đó.');
            }

            $refundTx = $this->refundHeldCoinsForWithdrawal(
                wallet: $wallet,
                withdrawal: $withdrawal,
                txDescription: "Hoàn lại {$withdrawal->amount_coin} Coin do Admin từ chối yêu cầu rút tiền ({$withdrawal->withdrawal_code})",
                ledgerDescription: "Hoàn trả Coin giữ chỗ do Admin từ chối yêu cầu ({$withdrawal->withdrawal_code})"
            );

            $meta = is_array($withdrawal->metadata) ? $withdrawal->metadata : [];
            if ($normalizedKey) {
                $meta['reject_idempotency_key'] = $normalizedKey;
            }

            $withdrawal->status = CreatorWithdrawalRequest::STATUS_REJECTED;
            $withdrawal->rejected_by = $admin->id;
            $withdrawal->rejected_at = now();
            $withdrawal->refund_transaction_id = $refundTx->id;
            $withdrawal->reason = $cleanReason;
            $withdrawal->metadata = $meta;
            $withdrawal->save();

            CreatorWithdrawalStatusHistory::create([
                'withdrawal_request_id' => $withdrawal->id,
                'old_status' => CreatorWithdrawalRequest::STATUS_PENDING,
                'new_status' => CreatorWithdrawalRequest::STATUS_REJECTED,
                'actor_id' => $admin->id,
                'actor_role' => 'admin',
                'reason' => $cleanReason,
                'metadata' => [
                    'admin_name' => $admin->name,
                    'refunded_coin' => (int) $withdrawal->amount_coin,
                    'refund_transaction_id' => $refundTx->id,
                ],
                'created_at' => now(),
            ]);

            DB::afterCommit(function () use ($withdrawal) {
                $this->notificationService()->notifyWithdrawalRejected($withdrawal);
            });

            return $withdrawal;
        });
    }

    /**
     * Admin: mark a processing withdrawal as verified bank transfer failure (processing -> failed) and refund held coins.
     */
    public function markFailed(
        User $admin,
        int $requestId,
        string $reason,
        ?string $bankErrorCode = null,
        array $metadata = [],
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest {
        $this->ensureActiveAdmin($admin);

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            abort(422, 'Vui lòng nhập lý do chuyển khoản thất bại.');
        }

        $cleanErrorCode = $bankErrorCode !== null && trim($bankErrorCode) !== ''
            ? strtoupper(trim($bankErrorCode))
            : null;
        $normalizedKey = $this->normalizeIdempotencyKey($idempotencyKey);

        // Strictly whitelist failure audit metadata fields (never store plaintext account number)
        $whitelistedMeta = [];
        foreach (['bank_channel', 'bank_reference', 'verified_at'] as $allowedKey) {
            if (isset($metadata[$allowedKey]) && is_scalar($metadata[$allowedKey])) {
                $whitelistedMeta[$allowedKey] = (string) $metadata[$allowedKey];
            }
        }

        $preCheck = CreatorWithdrawalRequest::select(['id', 'user_id'])->findOrFail($requestId);

        return DB::transaction(function () use ($admin, $requestId, $preCheck, $cleanReason, $cleanErrorCode, $whitelistedMeta, $normalizedKey) {
            // Mandatory lock ordering: Wallet -> CreatorWithdrawalRequest
            $wallet = Wallet::where('user_id', $preCheck->user_id)->lockForUpdate()->firstOrFail();

            $withdrawal = CreatorWithdrawalRequest::where('id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($admin)->authorize('manage', $withdrawal);

            if ($withdrawal->status === CreatorWithdrawalRequest::STATUS_FAILED) {
                $recordedKey = $withdrawal->metadata['mark_failed_idempotency_key'] ?? null;
                if ($normalizedKey && $recordedKey === $normalizedKey) {
                    return $withdrawal;
                }

                abort(422, 'Yêu cầu rút tiền này đã được đánh dấu thất bại trước đó.');
            }

            if ($withdrawal->status !== CreatorWithdrawalRequest::STATUS_PROCESSING) {
                abort(422, 'Chỉ có thể đánh dấu chuyển khoản thất bại khi yêu cầu đang ở trạng thái processing.');
            }

            if ($withdrawal->refund_transaction_id !== null) {
                abort(422, 'Yêu cầu rút tiền này đã được hoàn trả Coin trước đó.');
            }

            $refundTx = $this->refundHeldCoinsForWithdrawal(
                wallet: $wallet,
                withdrawal: $withdrawal,
                txDescription: "Hoàn lại {$withdrawal->amount_coin} Coin do chuyển khoản ngân hàng thất bại ({$withdrawal->withdrawal_code})",
                ledgerDescription: "Hoàn trả Coin giữ chỗ do giao dịch ngân hàng thất bại ({$withdrawal->withdrawal_code})"
            );

            $meta = is_array($withdrawal->metadata) ? $withdrawal->metadata : [];
            if ($normalizedKey) {
                $meta['mark_failed_idempotency_key'] = $normalizedKey;
            }
            if ($whitelistedMeta !== []) {
                $meta['failure_audit'] = $whitelistedMeta;
            }

            $withdrawal->status = CreatorWithdrawalRequest::STATUS_FAILED;
            $withdrawal->failed_by = $admin->id;
            $withdrawal->failed_at = now();
            $withdrawal->refund_transaction_id = $refundTx->id;
            $withdrawal->bank_error_code = $cleanErrorCode;
            $withdrawal->reason = $cleanReason;
            $withdrawal->metadata = $meta;
            $withdrawal->save();

            CreatorWithdrawalStatusHistory::create([
                'withdrawal_request_id' => $withdrawal->id,
                'old_status' => CreatorWithdrawalRequest::STATUS_PROCESSING,
                'new_status' => CreatorWithdrawalRequest::STATUS_FAILED,
                'actor_id' => $admin->id,
                'actor_role' => 'admin',
                'reason' => $cleanReason,
                'metadata' => array_merge($whitelistedMeta, [
                    'admin_name' => $admin->name,
                    'bank_error_code' => $cleanErrorCode,
                    'refunded_coin' => (int) $withdrawal->amount_coin,
                    'refund_transaction_id' => $refundTx->id,
                ]),
                'created_at' => now(),
            ]);

            DB::afterCommit(function () use ($withdrawal) {
                $this->notificationService()->notifyWithdrawalFailed($withdrawal);
            });

            return $withdrawal;
        });
    }

    /**
     * Admin: inspect wallet withdrawable reconciliation details and related ledgers.
     *
     * @return array<string, mixed>
     */
    public function getWalletReconciliationDetails(User $admin, int $walletId): array
    {
        $this->ensureActiveAdmin($admin);

        $wallet = Wallet::with('user:id,name,email,role,is_active')->findOrFail($walletId);
        $userId = (int) $wallet->user_id;

        $recentTransactions = CoinTransaction::where('user_id', $userId)
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'type', 'amount', 'balance_before', 'balance_after', 'reference_type', 'reference_id', 'refund_for_transaction_id', 'description', 'created_at']);

        $withdrawableLedgers = CreatorWithdrawableLedger::where('wallet_id', $wallet->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $revenueSummary = [
            'gross_creator_revenue' => (int) ComicRevenueDistribution::where('creator_id', $userId)->sum('creator_amount'),
            'total_debt_incurred' => (int) CreatorDebtLedger::where('creator_id', $userId)->where('type', 'debt_incurred')->sum('amount'),
            'total_debt_recovered' => (int) CreatorDebtLedger::where('creator_id', $userId)->where('type', 'debt_recovered')->sum('amount'),
            'total_clawback' => (int) ComicRefund::where('creator_id', $userId)->sum('creator_clawback_amount'),
            'total_revenue_tx' => (int) CoinTransaction::where('user_id', $userId)->where('type', 'creator_revenue')->sum('amount'),
            'total_clawback_tx' => (int) CoinTransaction::where('user_id', $userId)->where('type', 'creator_clawback')->sum('amount'),
        ];

        return [
            'wallet' => [
                'id' => (int) $wallet->id,
                'user_id' => $userId,
                'balance' => (int) $wallet->balance,
                'withdrawable_balance' => (int) $wallet->withdrawable_balance,
                'debt_balance' => (int) ($wallet->debt_balance ?? 0),
                'needs_withdrawal_reconciliation' => (bool) $wallet->needs_withdrawal_reconciliation,
                'reconciliation_reason' => $wallet->reconciliation_reason,
                'user' => $wallet->user ? [
                    'id' => (int) $wallet->user->id,
                    'name' => (string) $wallet->user->name,
                    'email' => (string) $wallet->user->email,
                    'role' => (string) $wallet->user->role,
                    'is_active' => (bool) $wallet->user->is_active,
                ] : null,
            ],
            'revenue_summary' => $revenueSummary,
            'recent_transactions' => $recentTransactions,
            'withdrawable_ledgers' => $withdrawableLedgers,
        ];
    }

    /**
     * Admin: manually reconcile a flagged wallet's withdrawable balance with required evidence & ledger entry.
     *
     * @return array<string, mixed>
     */
    public function reconcileWalletWithdrawable(
        User $admin,
        int $walletId,
        int $targetWithdrawableBalance,
        string $reason,
        string $evidenceReference,
        ?string $idempotencyKey = null
    ): array {
        $this->ensureActiveAdmin($admin);

        $cleanReason = trim($reason);
        $cleanEvidence = trim($evidenceReference);
        if ($cleanReason === '' || $cleanEvidence === '') {
            abort(422, 'Vui lòng cung cấp đầy đủ lý do và mã/căn cứ đối soát hợp lệ.');
        }

        $normalizedKey = $this->normalizeIdempotencyKey($idempotencyKey);

        return DB::transaction(function () use ($admin, $walletId, $targetWithdrawableBalance, $cleanReason, $cleanEvidence, $normalizedKey) {
            $wallet = Wallet::where('id', $walletId)->lockForUpdate()->firstOrFail();

            if ($normalizedKey) {
                $existingLedger = CreatorWithdrawableLedger::where('user_id', $wallet->user_id)
                    ->where('idempotency_key', $this->prefixIdempotencyKey('cwl_recon_', $normalizedKey))
                    ->lockForUpdate()
                    ->first();

                if ($existingLedger) {
                    return [
                        'wallet_id' => (int) $wallet->id,
                        'balance' => (int) $wallet->balance,
                        'withdrawable_balance' => (int) $wallet->withdrawable_balance,
                        'needs_withdrawal_reconciliation' => (bool) $wallet->needs_withdrawal_reconciliation,
                        'ledger_id' => (int) $existingLedger->id,
                        'is_idempotent_replay' => true,
                    ];
                }
            }

            if (! (bool) $wallet->needs_withdrawal_reconciliation) {
                abort(422, 'Ví này không ở trạng thái cần đối soát thủ công.');
            }

            $balance = (int) $wallet->balance;
            $debt = (int) ($wallet->debt_balance ?? 0);

            if ($targetWithdrawableBalance < 0 || $targetWithdrawableBalance > $balance) {
                abort(422, "Số dư withdrawable mục tiêu ({$targetWithdrawableBalance}) phải nằm trong khoảng [0, {$balance}].");
            }

            if ($debt > 0 && $targetWithdrawableBalance > 0) {
                abort(422, 'Ví đang có công nợ chưa thu hồi hết, không thể cấp số dư đủ điều kiện rút lớn hơn 0.');
            }

            $before = (int) $wallet->withdrawable_balance;
            $delta = abs($targetWithdrawableBalance - $before);
            $previousReason = $wallet->reconciliation_reason;

            $ledger = CreatorWithdrawableLedger::create([
                'wallet_id' => $wallet->id,
                'user_id' => $wallet->user_id,
                'coin_transaction_id' => null,
                'type' => CreatorWithdrawableLedger::TYPE_MANUAL_RECONCILIATION,
                'amount' => $delta,
                'withdrawable_before' => $before,
                'withdrawable_after' => $targetWithdrawableBalance,
                'admin_id' => $admin->id,
                'idempotency_key' => $normalizedKey ? $this->prefixIdempotencyKey('cwl_recon_', $normalizedKey) : null,
                'metadata' => [
                    'admin_id' => (int) $admin->id,
                    'admin_name' => (string) $admin->name,
                    'previous_reconciliation_reason' => $previousReason,
                    'evidence_reference' => $cleanEvidence,
                    'reason' => $cleanReason,
                    'wallet_balance_snapshot' => $balance,
                    'debt_balance_snapshot' => $debt,
                    'reconciled_at' => now()->toISOString(),
                ],
                'description' => "Đối soát thủ công bởi Admin #{$admin->id} ({$cleanEvidence}): {$cleanReason}",
                'created_at' => now(),
            ]);

            $wallet->withdrawable_balance = $targetWithdrawableBalance;
            $wallet->needs_withdrawal_reconciliation = false;
            $wallet->reconciliation_reason = null;
            $wallet->save();

            return [
                'wallet_id' => (int) $wallet->id,
                'balance' => (int) $wallet->balance,
                'withdrawable_before' => $before,
                'withdrawable_balance' => (int) $wallet->withdrawable_balance,
                'needs_withdrawal_reconciliation' => false,
                'ledger_id' => (int) $ledger->id,
                'is_idempotent_replay' => false,
            ];
        });
    }

    /**
     * Shared atomic refund helper for cancelling, rejecting, or marking failed a held withdrawal.
     * Must be invoked inside an active DB::transaction after locking Wallet then WithdrawalRequest.
     */
    protected function refundHeldCoinsForWithdrawal(
        Wallet $wallet,
        CreatorWithdrawalRequest $withdrawal,
        string $txDescription,
        string $ledgerDescription
    ): CoinTransaction {
        $amountCoin = (int) $withdrawal->amount_coin;
        $balanceBefore = (int) $wallet->balance;
        $balanceAfter = $balanceBefore + $amountCoin;
        $withdrawableBefore = (int) $wallet->withdrawable_balance;
        $withdrawableAfter = min($balanceAfter, $withdrawableBefore + $amountCoin);
        $actualRefunded = max(0, $withdrawableAfter - $withdrawableBefore);

        $wallet->balance = $balanceAfter;
        $wallet->withdrawable_balance = $withdrawableAfter;
        $wallet->save();

        $refundTx = CoinTransaction::create([
            'wallet_id' => $wallet->id,
            'user_id' => $withdrawal->user_id,
            'type' => 'withdrawal_refund',
            'amount' => $amountCoin,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'reference_type' => CreatorWithdrawalRequest::class,
            'reference_id' => $withdrawal->id,
            'idempotency_key' => 'wr_refund_' . $withdrawal->id,
            'description' => $txDescription,
            'created_at' => now(),
        ]);

        if ($actualRefunded > 0) {
            CreatorWithdrawableLedger::create([
                'wallet_id' => $wallet->id,
                'user_id' => $withdrawal->user_id,
                'coin_transaction_id' => $refundTx->id,
                'type' => CreatorWithdrawableLedger::TYPE_WITHDRAWAL_REFUND,
                'amount' => $actualRefunded,
                'withdrawable_before' => $withdrawableBefore,
                'withdrawable_after' => $withdrawableAfter,
                'reference_type' => CreatorWithdrawalRequest::class,
                'reference_id' => $withdrawal->id,
                'idempotency_key' => 'cwl_refund_wr_' . $withdrawal->id,
                'unique_marker' => 'cwl_refund_wr_' . $withdrawal->id,
                'metadata' => [
                    'withdrawal_code' => $withdrawal->withdrawal_code,
                ],
                'description' => $ledgerDescription,
                'created_at' => now(),
            ]);
        }

        return $refundTx;
    }

    public function formatBankAccountSummary(CreatorBankAccount $account): array
    {
        return [
            'id' => (int) $account->id,
            'bank_name' => (string) $account->bank_name,
            'bank_code' => $account->bank_code,
            'account_holder_name' => (string) $account->account_holder_name,
            'account_number_last4' => (string) $account->account_number_last4,
            'account_number_masked' => $account->getMaskedAccountNumber(),
            'branch' => $account->branch,
            'has_qr_image' => (bool) $account->qr_image_path,
            'qr_image_url' => $account->qr_image_path ? "/api/creator/bank-accounts/{$account->id}/qr" : null,
            'is_default' => (bool) $account->is_default,
            'created_at' => $account->created_at?->toISOString(),
            'updated_at' => $account->updated_at?->toISOString(),
        ];
    }

    public function formatBankAccountDetail(CreatorBankAccount $account): array
    {
        return array_merge($this->formatBankAccountSummary($account), [
            'account_number' => (string) $account->account_number_encrypted,
        ]);
    }

    public function formatWithdrawalSummary(CreatorWithdrawalRequest $req): array
    {
        return [
            'id' => (int) $req->id,
            'withdrawal_code' => (string) $req->withdrawal_code,
            'bank_account_id' => $req->bank_account_id ? (int) $req->bank_account_id : null,
            'bank_name' => (string) $req->bank_name,
            'bank_code' => $req->bank_code,
            'account_holder_name' => (string) $req->account_holder_name,
            'account_number_last4' => (string) $req->account_number_last4,
            'account_number_masked' => $req->getMaskedAccountNumber(),
            'branch' => $req->branch,
            'has_qr_image' => (bool) $req->qr_image_path,
            'amount_vnd' => (int) $req->amount_vnd,
            'amount_coin' => (int) $req->amount_coin,
            'exchange_rate' => (int) $req->exchange_rate,
            'fee_vnd' => (int) $req->fee_vnd,
            'net_amount_vnd' => (int) $req->net_amount_vnd,
            'status' => (string) $req->status,
            'can_cancel' => $req->canBeCancelledByCreator(),
            'reason' => $req->reason,
            'bank_transaction_reference' => $req->bank_transaction_reference,
            'processed_at' => $req->processed_at?->toISOString(),
            'paid_at' => $req->paid_at?->toISOString(),
            'rejected_at' => $req->rejected_at?->toISOString(),
            'failed_at' => $req->failed_at?->toISOString(),
            'cancelled_at' => $req->cancelled_at?->toISOString(),
            'created_at' => $req->created_at?->toISOString(),
            'updated_at' => $req->updated_at?->toISOString(),
        ];
    }

    public function formatWithdrawalDetail(CreatorWithdrawalRequest $req): array
    {
        $req->loadMissing('statusHistories');

        $transitions = $req->statusHistories
            ->filter(fn (CreatorWithdrawalStatusHistory $h) => $this->isRealStatusTransition($h))
            ->values();

        return array_merge($this->formatWithdrawalSummary($req), [
            'qr_image_url' => $req->qr_image_path ? "/api/creator/withdrawals/{$req->id}/qr" : null,
            'hold_transaction_id' => (int) $req->hold_transaction_id,
            'refund_transaction_id' => $req->refund_transaction_id ? (int) $req->refund_transaction_id : null,
            'bank_error_code' => $req->bank_error_code,
            'status_histories' => $transitions->map(fn (CreatorWithdrawalStatusHistory $h) => [
                'id' => (int) $h->id,
                'old_status' => $h->old_status,
                'new_status' => (string) $h->new_status,
                'actor_id' => $h->actor_role === 'creator' && $h->actor_id ? (int) $h->actor_id : null,
                'actor_role' => (string) $h->actor_role,
                'reason' => $h->reason,
                'created_at' => $h->created_at?->toISOString(),
            ])->all(),
        ]);
    }

    protected function ensureActiveCreator(User $creator): void
    {
        if (! $creator->is_active || ! in_array((string) $creator->role, ['creator', 'admin'], true)) {
            abort(403, 'Chỉ Creator đang hoạt động mới có quyền truy cập chức năng rút tiền.');
        }
    }

    protected function ensureActiveAdmin(User $admin): void
    {
        if (! $admin->is_active || (string) $admin->role !== 'admin') {
            abort(403, 'Chỉ Quản trị viên đang hoạt động mới có quyền thực hiện thao tác này.');
        }
    }

    protected function normalizeIdempotencyKey(?string $key): ?string
    {
        if ($key === null || trim($key) === '') {
            return null;
        }

        return substr(trim($key), 0, 64);
    }

    public function formatAdminWithdrawalSummary(CreatorWithdrawalRequest $req): array
    {
        $req->loadMissing(['user:id,name,email', 'processor:id,name,email', 'payer:id,name,email', 'rejecter:id,name,email', 'failer:id,name,email']);

        return [
            'id' => (int) $req->id,
            'withdrawal_code' => (string) $req->withdrawal_code,
            'creator_id' => (int) $req->user_id,
            'creator' => $req->user ? [
                'id' => (int) $req->user->id,
                'name' => (string) $req->user->name,
                'email' => (string) $req->user->email,
            ] : null,
            'amount_vnd' => (int) $req->amount_vnd,
            'amount_coin' => (int) $req->amount_coin,
            'exchange_rate' => (int) $req->exchange_rate,
            'fee_vnd' => (int) $req->fee_vnd,
            'net_amount_vnd' => (int) $req->net_amount_vnd,
            'status' => (string) $req->status,
            'bank_name' => (string) $req->bank_name,
            'bank_code' => $req->bank_code,
            'account_holder_name' => (string) $req->account_holder_name,
            'account_number_masked' => $req->getMaskedAccountNumber(),
            'account_number_last4' => (string) $req->account_number_last4,
            'branch' => $req->branch,
            'has_qr_image' => (bool) $req->qr_image_path,
            'qr_image_url' => $req->qr_image_path ? "/api/admin/withdrawals/{$req->id}/qr" : null,
            'created_at' => $req->created_at?->toISOString(),
            'processed_at' => $req->processed_at?->toISOString(),
            'paid_at' => $req->paid_at?->toISOString(),
            'rejected_at' => $req->rejected_at?->toISOString(),
            'failed_at' => $req->failed_at?->toISOString(),
            'cancelled_at' => $req->cancelled_at?->toISOString(),
            'processed_by' => $req->processor ? ['id' => (int) $req->processor->id, 'name' => (string) $req->processor->name] : null,
            'paid_by' => $req->payer ? ['id' => (int) $req->payer->id, 'name' => (string) $req->payer->name] : null,
            'rejected_by' => $req->rejecter ? ['id' => (int) $req->rejecter->id, 'name' => (string) $req->rejecter->name] : null,
            'failed_by' => $req->failer ? ['id' => (int) $req->failer->id, 'name' => (string) $req->failer->name] : null,
        ];
    }

    public function formatAdminWithdrawalDetail(CreatorWithdrawalRequest $req, ?User $admin = null): array
    {
        $req->loadMissing([
            'user.wallet:id,user_id,balance,withdrawable_balance,debt_balance,needs_withdrawal_reconciliation,reconciliation_reason',
            'statusHistories.actor:id,name,role',
            'sensitiveAccessLogs.actor:id,name,role',
        ]);

        $transitions = $req->statusHistories
            ->filter(fn (CreatorWithdrawalStatusHistory $h) => $this->isRealStatusTransition($h))
            ->values();

        $wallet = $req->user?->wallet;

        return array_merge($this->formatAdminWithdrawalSummary($req), [
            'reason' => $req->reason,
            'bank_transaction_reference' => $req->bank_transaction_reference,
            'bank_error_code' => $req->bank_error_code,
            'hold_transaction_id' => (int) $req->hold_transaction_id,
            'refund_transaction_id' => $req->refund_transaction_id ? (int) $req->refund_transaction_id : null,
            'creator_wallet' => $wallet ? [
                'id' => (int) $wallet->id,
                'balance' => (int) $wallet->balance,
                'withdrawable_balance' => (int) $wallet->withdrawable_balance,
                'debt_balance' => (int) ($wallet->debt_balance ?? 0),
                'needs_withdrawal_reconciliation' => (bool) $wallet->needs_withdrawal_reconciliation,
                'reconciliation_reason' => $wallet->reconciliation_reason,
            ] : null,
            'permissions' => [
                'can_reveal_bank_account' => $admin ? Gate::forUser($admin)->allows('revealBankAccount', $req) : false,
                'can_view_qr' => $admin ? Gate::forUser($admin)->allows('viewQr', $req) : false,
                'can_manage' => $admin ? Gate::forUser($admin)->allows('manage', $req) : false,
            ],
            'status_histories' => $transitions->map(fn (CreatorWithdrawalStatusHistory $h) => [
                'id' => (int) $h->id,
                'old_status' => $h->old_status,
                'new_status' => (string) $h->new_status,
                'actor_id' => $h->actor_id ? (int) $h->actor_id : null,
                'actor_role' => (string) $h->actor_role,
                'actor_name' => $h->actor?->name,
                'reason' => $h->reason,
                'metadata' => $h->metadata,
                'created_at' => $h->created_at?->toISOString(),
            ])->all(),
            'sensitive_access_logs' => $req->sensitiveAccessLogs->map(fn (CreatorWithdrawalSensitiveAccessLog $log) => [
                'id' => (int) $log->id,
                'action' => (string) $log->action,
                'actor_id' => $log->actor_id ? (int) $log->actor_id : null,
                'actor_role' => (string) $log->actor_role,
                'actor_name' => $log->actor?->name,
                'reason' => (string) $log->reason,
                'ip_address' => $log->ip_address,
                'metadata' => $log->metadata,
                'created_at' => $log->created_at?->toISOString(),
            ])->all(),
        ]);
    }

    protected function isRealStatusTransition(CreatorWithdrawalStatusHistory $history): bool
    {
        if (($history->metadata['action'] ?? null) === 'reveal_bank_account') {
            return false;
        }

        return $history->old_status === null || $history->old_status !== $history->new_status;
    }

    protected function normalizeAccountNumber(string $raw): string
    {
        $clean = preg_replace('/[\s\-]+/', '', trim($raw));
        if (! $clean || ! preg_match('/^[A-Za-z0-9]{6,30}$/', $clean)) {
            abort(422, 'Số tài khoản ngân hàng không hợp lệ (chỉ gồm 6–30 ký tự chữ/số).');
        }

        return $clean;
    }

    protected function storePrivateQrImage(UploadedFile $file, string $directory): string
    {
        $realPath = $file->getRealPath();
        $imageInfo = $realPath ? @getimagesize($realPath) : false;
        if ($imageInfo === false || ! in_array($imageInfo['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
            abort(422, 'Tệp tải lên không phải là ảnh QR hợp lệ (chỉ hỗ trợ JPG, PNG, WEBP).');
        }

        $ext = match ($imageInfo['mime']) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'png',
        };

        $filename = Str::uuid()->toString() . '.' . $ext;
        $storedPath = $file->storeAs($directory, $filename, self::PRIVATE_DISK);

        if (! $storedPath) {
            abort(500, 'Không thể lưu ảnh QR ngân hàng.');
        }

        return $storedPath;
    }

    protected function deleteQrIfUnreferenced(string $path): void
    {
        $stillUsedInRequests = CreatorWithdrawalRequest::where('qr_image_path', $path)->exists();
        $stillUsedInAccounts = CreatorBankAccount::where('qr_image_path', $path)->exists();

        if (! $stillUsedInRequests && ! $stillUsedInAccounts) {
            Storage::disk(self::PRIVATE_DISK)->delete($path);
        }
    }

    protected function generateUniqueWithdrawalCode(): string
    {
        $datePrefix = now()->format('Ymd');
        $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $suffix = '';
            for ($i = 0; $i < 4; $i++) {
                $suffix .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $code = "WR{$datePrefix}{$suffix}";
            if (! CreatorWithdrawalRequest::where('withdrawal_code', $code)->exists()) {
                return $code;
            }
        }

        return 'WR' . $datePrefix . strtoupper(Str::random(6));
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

    protected function isDuplicateIdempotencyViolation(QueryException $e): bool
    {
        $errorCode = $e->errorInfo[1] ?? 0;
        $msg = $e->getMessage();

        return ($errorCode === 1062 || $errorCode === 19 || str_contains($msg, 'UNIQUE constraint failed'))
            && (str_contains($msg, 'idempotency_key') || str_contains($msg, 'uk_cwr_user_idempotency'));
    }
}
