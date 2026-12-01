<?php

namespace Tests\Feature;

use App\Models\CoinTransaction;
use App\Models\CreatorBankAccount;
use App\Models\CreatorWithdrawableLedger;
use App\Models\CreatorWithdrawalRequest;
use App\Models\CreatorWithdrawalSensitiveAccessLog;
use App\Models\CreatorWithdrawalStatusHistory;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminWithdrawalProcessingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['coin.rate' => 1000]);
        config(['coin.withdrawal.min_vnd' => 50000]);
    }

    protected function createUser(string $role = 'creator', bool $isActive = true): User
    {
        static $counter = 1;
        $counter++;

        $user = new User([
            'name' => ucfirst($role) . " AdminP4 {$counter}",
            'email' => "p4_{$role}_{$counter}_" . uniqid() . '@test.com',
            'password' => bcrypt('password123'),
        ]);
        $user->role = $role;
        $user->is_active = $isActive;
        $user->save();

        return $user;
    }

    protected function createWallet(User $user, int $balance, int $withdrawable, int $debt = 0, bool $needsRecon = false, ?string $reason = null): Wallet
    {
        return Wallet::create([
            'user_id' => $user->id,
            'balance' => $balance,
            'withdrawable_balance' => $withdrawable,
            'debt_balance' => $debt,
            'needs_withdrawal_reconciliation' => $needsRecon,
            'reconciliation_reason' => $reason ?? ($needsRecon ? '[REVENUE_DISTRIBUTION_MISMATCH] Sai lệch doanh thu thử nghiệm' : null),
        ]);
    }

    protected function createPendingWithdrawal(User $creator, int $amountVnd = 100000, bool $withQr = false): array
    {
        $payload = [
            'bank_name' => 'Vietcombank',
            'bank_code' => '970436',
            'account_holder_name' => 'NGUYEN VAN A',
            'account_number' => '0011009998888',
            'branch' => 'Ha Noi',
            'is_default' => true,
        ];

        if ($withQr) {
            $payload['qr_image'] = UploadedFile::fake()->image('qr.png', 150, 150);
            $bankRes = $this->actingAs($creator, 'sanctum')->post('/api/creator/bank-accounts', $payload);
        } else {
            $bankRes = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/bank-accounts', $payload);
        }
        $bankRes->assertStatus(201);
        $bankId = $bankRes->json('data.id');

        $wrRes = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => $amountVnd,
            'bank_account_id' => $bankId,
            'note' => 'Creator withdrawal request',
        ]);
        $wrRes->assertStatus(201);

        return [
            'bank' => CreatorBankAccount::findOrFail($bankId),
            'withdrawal' => CreatorWithdrawalRequest::findOrFail($wrRes->json('data.id')),
        ];
    }

    public function test_admin_start_processing_transitions_pending_and_blocks_duplicate_or_unauthorized(): void
    {
        $admin1 = $this->createUser('admin');
        $admin2 = $this->createUser('admin');
        $inactiveAdmin = $this->createUser('admin', isActive: false);
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $wallet = $this->createWallet($creator, 200, 200);
        $wr = $this->createPendingWithdrawal($creator, 100000)['withdrawal'];

        // Non-admin / inactive admin / non-existent blocked
        $this->actingAs($creator, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")->assertStatus(403);
        $this->actingAs($reader, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")->assertStatus(403);
        $this->actingAs($inactiveAdmin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")->assertStatus(403);
        $this->actingAs($admin1, 'sanctum')->postJson('/api/admin/withdrawals/999999/start-processing')->assertStatus(404);

        // Spoofing rejected
        $this->actingAs($admin1, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/start-processing", [
            'status' => 'paid',
            'processed_by' => $admin2->id,
        ])->assertStatus(422);

        $idemKey = 'start-' . uniqid();
        $res = $this->actingAs($admin1, 'sanctum')
            ->withHeader('X-Idempotency-Key', $idemKey)
            ->postJson("/api/admin/withdrawals/{$wr->id}/start-processing");

        $res->assertStatus(200)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.processed_by.id', $admin1->id);

        // Balances & ledgers unchanged
        $wallet->refresh();
        $this->assertSame(100, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);
        $this->assertSame(1, CoinTransaction::where('user_id', $creator->id)->count());
        $this->assertSame(1, CreatorWithdrawableLedger::where('user_id', $creator->id)->count());
        $this->assertSame(2, CreatorWithdrawalStatusHistory::where('withdrawal_request_id', $wr->id)->count());

        // Second admin cannot start-processing the same request
        $this->flushHeaders();
        $this->actingAs($admin2, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")
            ->assertStatus(422);

        // Same admin calling without matching key or with different key fails 422; calling with same key replays cleanly without extra history
        $this->actingAs($admin1, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")
            ->assertStatus(422);

        $this->actingAs($admin1, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'different-key-' . uniqid())
            ->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")
            ->assertStatus(422);

        $this->flushHeaders();
        $this->actingAs($admin1, 'sanctum')
            ->withHeader('X-Idempotency-Key', $idemKey)
            ->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'processing');

        $this->flushHeaders();
        $this->assertSame(2, CreatorWithdrawalStatusHistory::where('withdrawal_request_id', $wr->id)->count());
    }

    public function test_admin_confirm_paid_does_not_deduct_coins_again_and_enforces_fsm(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $wallet = $this->createWallet($creator, 200, 200);

        $wr1 = $this->createPendingWithdrawal($creator, 100000)['withdrawal'];
        $wr2 = $this->createPendingWithdrawal($creator, 50000)['withdrawal'];

        // Confirm paid on pending directly MUST fail 422
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr1->id}/confirm-paid", [
                'bank_transaction_reference' => 'VCB-001',
            ])
            ->assertStatus(422);

        // Start processing wr1
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/start-processing")->assertStatus(200);

        // Processing -> rejected MUST fail 422 (strict state machine)
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/reject", [
            'reason' => 'Not allowed when processing',
        ])->assertStatus(422);

        $paidKey = 'paid-' . uniqid();
        $res = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Idempotency-Key', $paidKey)
            ->postJson("/api/admin/withdrawals/{$wr1->id}/confirm-paid", [
                'bank_transaction_reference' => 'VCB-999111',
                'note' => 'Da chuyen khoan qua VCB Digibank',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.paid_by.id', $admin->id)
            ->assertJsonPath('data.bank_transaction_reference', 'VCB-999111');

        // Critically: NO second coin deduction, NO new CoinTransaction, NO new CreatorWithdrawableLedger
        $wallet->refresh();
        $this->assertSame(50, (int) $wallet->balance); // 200 - 100 (wr1) - 50 (wr2)
        $this->assertSame(50, (int) $wallet->withdrawable_balance);
        $this->assertSame(2, CoinTransaction::where('user_id', $creator->id)->count()); // only 2 holds
        $this->assertSame(2, CreatorWithdrawableLedger::where('user_id', $creator->id)->count());
        $this->assertSame(3, CreatorWithdrawalStatusHistory::where('withdrawal_request_id', $wr1->id)->count());

        // Calling confirm-paid again without key fails 422; with same key replays 200 without duplicate history
        $this->flushHeaders();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/confirm-paid", [
            'bank_transaction_reference' => 'VCB-999112',
        ])->assertStatus(422);

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Idempotency-Key', $paidKey)
            ->postJson("/api/admin/withdrawals/{$wr1->id}/confirm-paid", [
                'bank_transaction_reference' => 'VCB-999111',
            ])
            ->assertStatus(200);
        $this->flushHeaders();
        $this->assertSame(3, CreatorWithdrawalStatusHistory::where('withdrawal_request_id', $wr1->id)->count());

        // Cannot transition paid -> failed or start-processing
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/mark-failed", [
            'reason' => 'Cannot fail after paid',
        ])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/start-processing")->assertStatus(422);

        // Duplicate bank_transaction_reference across another paid request blocked
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr2->id}/start-processing")->assertStatus(200);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr2->id}/confirm-paid", [
            'bank_transaction_reference' => 'VCB-999111',
        ])->assertStatus(422);
    }

    public function test_admin_reject_pending_refunds_coins_once_and_rolls_back_on_error(): void
    {
        $admin1 = $this->createUser('admin');
        $admin2 = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $wallet = $this->createWallet($creator, 150, 100);
        $wr = $this->createPendingWithdrawal($creator, 100000)['withdrawal'];

        $wallet->refresh();
        $this->assertSame(50, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);

        // Reason required
        $this->actingAs($admin1, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/reject", [
            'reason' => '',
        ])->assertStatus(422);

        // Mid-transaction failure must roll back completely
        CreatorWithdrawalStatusHistory::creating(function () {
            throw new \RuntimeException('Simulated failure during reject');
        });
        try {
            $this->actingAs($admin1, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/reject", [
                'reason' => 'Thong tin khong hop le',
            ])->assertStatus(500);
        } finally {
            CreatorWithdrawalStatusHistory::flushEventListeners();
            CreatorWithdrawalStatusHistory::clearBootedModels();
        }

        $wallet->refresh();
        $this->assertSame(50, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertSame('pending', $wr->fresh()->status);
        $this->assertSame(0, CoinTransaction::where('user_id', $creator->id)->where('type', 'withdrawal_refund')->count());

        // Successful reject
        $res = $this->actingAs($admin1, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/reject", [
            'reason' => 'Tai khoan ngan hang khong trung khop',
        ]);
        $res->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejected_by.id', $admin1->id)
            ->assertJsonPath('data.reason', 'Tai khoan ngan hang khong trung khop');

        $wallet->refresh();
        $this->assertSame(150, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);
        $this->assertSame(1, CoinTransaction::where('user_id', $creator->id)->where('type', 'withdrawal_refund')->count());
        $this->assertSame(1, CreatorWithdrawableLedger::where('user_id', $creator->id)->where('type', CreatorWithdrawableLedger::TYPE_WITHDRAWAL_REFUND)->count());

        // Second admin trying to reject again fails 422 and never refunds twice
        $this->actingAs($admin2, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/reject", [
            'reason' => 'Second reject attempt',
        ])->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(150, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);
        $this->assertSame(1, CoinTransaction::where('user_id', $creator->id)->where('type', 'withdrawal_refund')->count());

        // Rejecting cancelled request fails 422
        $wr2 = $this->createPendingWithdrawal($creator, 50000)['withdrawal'];
        $this->actingAs($creator, 'sanctum')->postJson("/api/creator/withdrawals/{$wr2->id}/cancel")->assertStatus(200);
        $this->actingAs($admin1, 'sanctum')->postJson("/api/admin/withdrawals/{$wr2->id}/reject", [
            'reason' => 'Cannot reject cancelled',
        ])->assertStatus(422);
    }

    public function test_admin_mark_failed_refunds_processing_once_and_rolls_back_on_error(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $wallet = $this->createWallet($creator, 100, 100);
        $wr = $this->createPendingWithdrawal($creator, 100000)['withdrawal'];

        // Mark failed on pending MUST fail 422
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/mark-failed", [
            'reason' => 'Not processing yet',
        ])->assertStatus(422);

        // Move to processing
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")->assertStatus(200);

        // Mid-transaction failure rolls back atomically
        CreatorWithdrawalStatusHistory::creating(function () {
            throw new \RuntimeException('Simulated failure during markFailed');
        });
        try {
            $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/mark-failed", [
                'reason' => 'Ngan hang bao loi',
                'bank_error_code' => 'ERR_ACC',
            ])->assertStatus(500);
        } finally {
            CreatorWithdrawalStatusHistory::flushEventListeners();
            CreatorWithdrawalStatusHistory::clearBootedModels();
        }

        $wallet->refresh();
        $this->assertSame(0, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertSame('processing', $wr->fresh()->status);

        // Valid mark failed
        $res = $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/mark-failed", [
            'reason' => 'Ngan hang thu huong tu choi giao dich do sai so tai khoan',
            'bank_error_code' => 'err_invalid_acc',
            'metadata' => [
                'bank_channel' => 'NAPAS247',
                'bank_reference' => 'ERR-5544',
                'unwhitelisted_secret' => 'should-be-dropped',
            ],
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failed_by.id', $admin->id)
            ->assertJsonPath('data.bank_error_code', 'ERR_INVALID_ACC');

        $wallet->refresh();
        $this->assertSame(100, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);
        $this->assertSame(1, CoinTransaction::where('user_id', $creator->id)->where('type', 'withdrawal_refund')->count());
        $this->assertArrayNotHasKey('unwhitelisted_secret', $wr->fresh()->metadata['failure_audit'] ?? []);

        // Mark failed second time MUST fail 422 and never refund twice
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/mark-failed", [
            'reason' => 'Second mark failed',
        ])->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(100, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);
    }

    public function test_admin_list_detail_reveal_and_private_qr_security(): void
    {
        $admin = $this->createUser('admin');
        $creator1 = $this->createUser('creator');
        $creator2 = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $this->createWallet($creator1, 300, 300);
        $this->createWallet($creator2, 300, 300);

        $wr1 = $this->createPendingWithdrawal($creator1, 100000, withQr: true)['withdrawal'];
        $wr2 = $this->createPendingWithdrawal($creator2, 50000, withQr: false)['withdrawal'];
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr2->id}/start-processing")->assertStatus(200);

        // List with pagination, status filter, search, creator filter
        $listRes = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/withdrawals?status=pending&per_page=10&q=' . $wr1->withdrawal_code);
        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.withdrawal_code', $wr1->withdrawal_code)
            ->assertJsonPath('data.0.account_number_masked', '******8888')
            ->assertJsonPath('stats.pending_count', 1)
            ->assertJsonPath('stats.processing_count', 1)
            ->assertJsonMissingPath('data.0.account_number')
            ->assertJsonMissingPath('data.0.account_number_encrypted')
            ->assertJsonMissingPath('data.0.qr_image_path');

        // Detail masks account number by default & never exposes private storage path
        $detailRes = $this->actingAs($admin, 'sanctum')->getJson("/api/admin/withdrawals/{$wr1->id}");
        $detailRes->assertStatus(200)
            ->assertJsonPath('data.account_number_masked', '******8888')
            ->assertJsonPath('data.qr_image_url', "/api/admin/withdrawals/{$wr1->id}/qr")
            ->assertJsonMissingPath('data.account_number')
            ->assertJsonMissingPath('data.account_number_encrypted')
            ->assertJsonMissingPath('data.qr_image_path');

        // Explicit reveal endpoint requires valid reason, decrypts for Admin & writes separated audit trail (Creator/Reader blocked)
        $this->actingAs($creator1, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/reveal-bank-account", [
            'reason' => 'Creator trying to access admin reveal',
        ])->assertStatus(403);
        $this->actingAs($reader, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/reveal-bank-account", [
            'reason' => 'Reader trying to access admin reveal',
        ])->assertStatus(403);

        $revealRes = $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/reveal-bank-account", [
            'reason' => 'Doi soat chuyen khoan thu cong dot chi tra T12',
        ]);
        $revealRes->assertStatus(200)
            ->assertJsonPath('data.account_number', '0011009998888');

        $cacheControl = (string) $revealRes->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertSame('no-cache', $revealRes->headers->get('Pragma'));

        $this->assertDatabaseHas('creator_withdrawal_sensitive_access_logs', [
            'withdrawal_request_id' => $wr1->id,
            'actor_id' => $admin->id,
            'actor_role' => 'admin',
            'action' => CreatorWithdrawalSensitiveAccessLog::ACTION_REVEAL_BANK_ACCOUNT,
            'reason' => 'Doi soat chuyen khoan thu cong dot chi tra T12',
        ]);
        $this->assertSame(1, CreatorWithdrawalStatusHistory::where('withdrawal_request_id', $wr1->id)->count());

        // Private QR stream works for Admin, blocked for Creator/Reader
        $this->actingAs($admin, 'sanctum')->get("/api/admin/withdrawals/{$wr1->id}/qr")->assertStatus(200);
        $this->actingAs($creator1, 'sanctum')->get("/api/admin/withdrawals/{$wr1->id}/qr")->assertStatus(403);
    }

    public function test_admin_manual_wallet_reconciliation_enforces_rules_audit_and_rollback(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $flaggedWallet = $this->createWallet($creator, 200, 0, debt: 0, needsRecon: true);
        $cleanWallet = $this->createWallet($reader, 100, 50, debt: 0, needsRecon: false);

        // Non-admin blocked
        $this->actingAs($creator, 'sanctum')->getJson("/api/admin/wallets/{$flaggedWallet->id}/withdrawal-reconciliation")->assertStatus(403);
        $this->actingAs($creator, 'sanctum')->postJson("/api/admin/wallets/{$flaggedWallet->id}/withdrawal-reconciliation", [
            'target_withdrawable_balance' => 200,
            'reason' => 'Self approve attempt',
            'evidence_reference' => 'AUDIT-1',
        ])->assertStatus(403);

        // Admin inspects reconciliation details
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/admin/wallets/{$flaggedWallet->id}/withdrawal-reconciliation")
            ->assertStatus(200)
            ->assertJsonPath('data.wallet.needs_withdrawal_reconciliation', true)
            ->assertJsonPath('data.wallet.balance', 200);

        // Missing evidence / short reason / invalid target (> balance) / spoofing balance blocked
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/wallets/{$flaggedWallet->id}/withdrawal-reconciliation", [
            'target_withdrawable_balance' => 140,
            'reason' => 'Too short',
        ])->assertStatus(422);

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/wallets/{$flaggedWallet->id}/withdrawal-reconciliation", [
            'target_withdrawable_balance' => 250,
            'reason' => 'Exceeds total wallet balance',
            'evidence_reference' => 'AUDIT-2026-01',
        ])->assertStatus(422);

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/wallets/{$flaggedWallet->id}/withdrawal-reconciliation", [
            'target_withdrawable_balance' => 140,
            'reason' => 'Spoofing balance field attempt',
            'evidence_reference' => 'AUDIT-2026-01',
            'balance' => 999,
        ])->assertStatus(422);

        // Clean wallet not flagged cannot be reconciled arbitrarily
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/wallets/{$cleanWallet->id}/withdrawal-reconciliation", [
            'target_withdrawable_balance' => 100,
            'reason' => 'Attempt on unflagged wallet',
            'evidence_reference' => 'AUDIT-2026-01',
        ])->assertStatus(422);

        // Exception mid-transaction rolls back reconciliation cleanly
        CreatorWithdrawableLedger::creating(function () {
            throw new \RuntimeException('Simulated failure during manual reconciliation');
        });
        try {
            $this->actingAs($admin, 'sanctum')->postJson("/api/admin/wallets/{$flaggedWallet->id}/withdrawal-reconciliation", [
                'target_withdrawable_balance' => 140,
                'reason' => 'Doi soat lai doanh thu ban truyen VIP ky 11/2026',
                'evidence_reference' => 'AUDIT-2026-12-01',
            ])->assertStatus(500);
        } finally {
            CreatorWithdrawableLedger::flushEventListeners();
            CreatorWithdrawableLedger::clearBootedModels();
        }
        $flaggedWallet->refresh();
        $this->assertTrue((bool) $flaggedWallet->needs_withdrawal_reconciliation);
        $this->assertSame(0, (int) $flaggedWallet->withdrawable_balance);

        // Valid reconciliation unlocks withdrawal and leaves balance untouched
        $reconRes = $this->actingAs($admin, 'sanctum')->postJson("/api/admin/wallets/{$flaggedWallet->id}/withdrawal-reconciliation", [
            'target_withdrawable_balance' => 140,
            'reason' => 'Doi soat lai doanh thu ban truyen VIP ky 11/2026',
            'evidence_reference' => 'AUDIT-2026-12-01',
        ]);
        $reconRes->assertStatus(200)
            ->assertJsonPath('data.balance', 200)
            ->assertJsonPath('data.withdrawable_before', 0)
            ->assertJsonPath('data.withdrawable_balance', 140)
            ->assertJsonPath('data.needs_withdrawal_reconciliation', false);

        $flaggedWallet->refresh();
        $this->assertSame(200, (int) $flaggedWallet->balance);
        $this->assertSame(140, (int) $flaggedWallet->withdrawable_balance);
        $this->assertFalse((bool) $flaggedWallet->needs_withdrawal_reconciliation);
        $this->assertNull($flaggedWallet->reconciliation_reason);

        $this->assertDatabaseHas('creator_withdrawable_ledgers', [
            'wallet_id' => $flaggedWallet->id,
            'type' => CreatorWithdrawableLedger::TYPE_MANUAL_RECONCILIATION,
            'amount' => 140,
            'withdrawable_before' => 0,
            'withdrawable_after' => 140,
            'admin_id' => $admin->id,
        ]);

        // Creator can now withdraw up to 140,000 VND
        $bankRes = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/bank-accounts', [
            'bank_name' => 'ACB',
            'account_holder_name' => 'NGUYEN VAN A',
            'account_number' => '1122334455',
        ]);
        $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 140000,
            'bank_account_id' => $bankRes->json('data.id'),
        ])->assertStatus(201);
    }

    public function test_concurrent_style_creator_cancel_and_admin_start_processing_only_one_wins(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $wallet = $this->createWallet($creator, 100, 100);
        $wr = $this->createPendingWithdrawal($creator, 50000)['withdrawal'];

        // Creator cancels first -> Admin start-processing must fail 422
        $this->actingAs($creator, 'sanctum')->postJson("/api/creator/withdrawals/{$wr->id}/cancel")->assertStatus(200);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(100, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);

        // Second request: Admin starts processing first -> Creator cancel must fail 422
        $wr2 = $this->createPendingWithdrawal($creator, 50000)['withdrawal'];
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr2->id}/start-processing")->assertStatus(200);
        $this->actingAs($creator, 'sanctum')->postJson("/api/creator/withdrawals/{$wr2->id}/cancel")->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(50, (int) $wallet->balance);
        $this->assertSame(50, (int) $wallet->withdrawable_balance);
    }

    public function test_reveal_bank_account_policy_denial_blocks_unauthorized_admin(): void
    {
        $restrictedAdmin = $this->createUser('admin', isActive: true);
        $creator = $this->createUser('creator', isActive: true);
        $this->createWallet($creator, 200, 200);
        $wr = $this->createPendingWithdrawal($creator, 100000)['withdrawal'];

        Gate::before(function (User $user, string $ability) use ($restrictedAdmin) {
            if ((int) $user->id === (int) $restrictedAdmin->id && $ability === 'revealBankAccount') {
                return false;
            }

            return null;
        });

        $this->actingAs($restrictedAdmin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr->id}/reveal-bank-account", [
                'reason' => 'Restricted admin without reveal capability',
            ])
            ->assertStatus(403);

        // Detail endpoint reflects Policy permissions accurately so Admin Hub UI disables unauthorized actions
        $detailRes = $this->actingAs($restrictedAdmin, 'sanctum')
            ->getJson("/api/admin/withdrawals/{$wr->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.permissions.can_reveal_bank_account', false)
            ->assertJsonPath('data.permissions.can_view_qr', true)
            ->assertJsonPath('data.permissions.can_manage', true)
            ->assertJsonPath('data.creator_wallet.balance', 100);

        $this->assertArrayNotHasKey('account_number', $detailRes->json('data'));
        $this->assertSame(0, CreatorWithdrawalSensitiveAccessLog::where('withdrawal_request_id', $wr->id)->count());
    }

    public function test_admin_policy_gates_view_any_view_qr_manage_and_stats_totals(): void
    {
        $admin = $this->createUser('admin', isActive: true);
        $readOnlyAdmin = $this->createUser('admin', isActive: true);
        $blockedListAdmin = $this->createUser('admin', isActive: true);
        $creator = $this->createUser('creator', isActive: true);

        $this->createWallet($creator, 300, 300);
        $wr1 = $this->createPendingWithdrawal($creator, 100000, withQr: true)['withdrawal'];
        $wr2 = $this->createPendingWithdrawal($creator, 50000, withQr: false)['withdrawal'];

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/start-processing")->assertStatus(200);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr1->id}/confirm-paid", [
            'bank_transaction_reference' => 'VCB-P53-001',
        ])->assertStatus(200);

        // Verify stats include total_requested_amount_vnd and paid_amount_vnd from real DB
        $listRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/withdrawals')
            ->assertStatus(200)
            ->assertJsonPath('stats.total_requests', 2)
            ->assertJsonPath('stats.total_requested_amount_vnd', 150000)
            ->assertJsonPath('stats.paid_amount_vnd', 100000)
            ->assertJsonPath('stats.pending_amount_vnd', 50000);

        $this->assertArrayNotHasKey('account_number', $listRes->json('data.0'));

        Gate::before(function (User $user, string $ability) use ($readOnlyAdmin, $blockedListAdmin) {
            if ((int) $user->id === (int) $blockedListAdmin->id && $ability === 'viewAny') {
                return false;
            }
            if ((int) $user->id === (int) $readOnlyAdmin->id && in_array($ability, ['manage', 'viewQr'], true)) {
                return false;
            }

            return null;
        });

        // viewAny denied -> 403
        $this->actingAs($blockedListAdmin, 'sanctum')
            ->getJson('/api/admin/withdrawals')
            ->assertStatus(403);

        // viewQr & manage denied -> 403 on QR stream and transitions, while detail reflects permissions = false
        $this->actingAs($readOnlyAdmin, 'sanctum')
            ->getJson("/api/admin/withdrawals/{$wr2->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.permissions.can_manage', false)
            ->assertJsonPath('data.permissions.can_view_qr', false);

        $this->actingAs($readOnlyAdmin, 'sanctum')
            ->get("/api/admin/withdrawals/{$wr1->id}/qr")
            ->assertStatus(403);

        $this->actingAs($readOnlyAdmin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr2->id}/start-processing")
            ->assertStatus(403);

        $this->actingAs($readOnlyAdmin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr2->id}/reject", ['reason' => 'Not allowed'])
            ->assertStatus(403);
    }

    public function test_reveal_bank_account_security_authorization_audit_and_timeline_separation(): void
    {
        $admin = $this->createUser('admin', isActive: true);
        $inactiveAdmin = $this->createUser('admin', isActive: false);
        $creator = $this->createUser('creator', isActive: true);
        $this->createWallet($creator, 200, 200);

        $wr = $this->createPendingWithdrawal($creator, 100000)['withdrawal'];
        $plaintextAccount = '0011009998888';

        // 1. Inactive admin & non-existent withdrawal blocked
        $this->actingAs($inactiveAdmin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr->id}/reveal-bank-account", [
                'reason' => 'Inactive admin check',
            ])
            ->assertStatus(403);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/withdrawals/999999/reveal-bank-account', [
                'reason' => 'Non existent withdrawal check',
            ])
            ->assertStatus(404);

        // 2. Missing, empty, short reason or spoofing fields rejected 422
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr->id}/reveal-bank-account", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr->id}/reveal-bank-account", [
                'reason' => 'abc',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr->id}/reveal-bank-account", [
                'reason' => 'Valid reason with spoofing attempt',
                'actor_id' => 999,
            ])
            ->assertStatus(422);

        // 3. Capture application logs and assert plaintext account number NEVER appears in logs
        $capturedLogs = [];
        Log::listen(function ($event) use (&$capturedLogs) {
            $capturedLogs[] = json_encode([
                'message' => $event->message,
                'context' => $event->context,
            ], JSON_UNESCAPED_UNICODE);
        });

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$wr->id}/reveal-bank-account", [
                'reason' => 'Xac minh thong tin thu huong truoc khi chuyen khoan',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.account_number', $plaintextAccount)
            ->assertJsonPath('data.account_number_masked', '******8888');

        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $res->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $res->headers->get('Pragma'));
        $this->assertSame('0', (string) $res->headers->get('Expires'));

        // Verify plaintext account number never appears in any log line or sensitive audit metadata
        $allLogs = implode("\n", $capturedLogs);
        $this->assertStringNotContainsString($plaintextAccount, $allLogs);

        $auditLog = CreatorWithdrawalSensitiveAccessLog::where('withdrawal_request_id', $wr->id)->firstOrFail();
        $this->assertSame((int) $admin->id, (int) $auditLog->actor_id);
        $this->assertSame(CreatorWithdrawalSensitiveAccessLog::ACTION_REVEAL_BANK_ACCOUNT, $auditLog->action);
        $this->assertSame('Xac minh thong tin thu huong truoc khi chuyen khoan', $auditLog->reason);
        $this->assertNotNull($auditLog->created_at);
        $this->assertStringNotContainsString($plaintextAccount, json_encode($auditLog->metadata));

        // Audit log is append-only (updating/deleting blocked)
        $this->expectException(\LogicException::class);
        $auditLog->update(['reason' => 'Tampered']);
    }

    public function test_reveal_does_not_create_fake_transition_or_pollute_creator_and_admin_timelines(): void
    {
        $admin = $this->createUser('admin', isActive: true);
        $creator = $this->createUser('creator', isActive: true);
        $this->createWallet($creator, 200, 200);
        $wr = $this->createPendingWithdrawal($creator, 100000)['withdrawal'];

        // Perform multiple reveals while pending
        for ($i = 1; $i <= 2; $i++) {
            $this->actingAs($admin, 'sanctum')
                ->postJson("/api/admin/withdrawals/{$wr->id}/reveal-bank-account", [
                    'reason' => "Kiem tra tai khoan lan {$i} truoc khi xu ly",
                ])
                ->assertStatus(200);
        }

        // Withdrawal status remains pending and status_histories still has ONLY the initial null -> pending row
        $this->assertSame('pending', $wr->fresh()->status);
        $this->assertSame(1, CreatorWithdrawalStatusHistory::where('withdrawal_request_id', $wr->id)->count());
        $this->assertSame(2, CreatorWithdrawalSensitiveAccessLog::where('withdrawal_request_id', $wr->id)->count());

        // Even if a legacy reveal_bank_account row existed in creator_withdrawal_status_histories,
        // both Creator and Admin timelines filter it out cleanly.
        CreatorWithdrawalStatusHistory::create([
            'withdrawal_request_id' => $wr->id,
            'old_status' => 'pending',
            'new_status' => 'pending',
            'actor_id' => $admin->id,
            'actor_role' => 'admin',
            'reason' => 'Legacy reveal row',
            'metadata' => ['action' => 'reveal_bank_account'],
            'created_at' => now(),
        ]);

        // Creator timeline must ONLY contain the 1 genuine transition and MUST NOT expose sensitive_access_logs
        $creatorDetail = $this->actingAs($creator, 'sanctum')
            ->getJson("/api/creator/withdrawals/{$wr->id}")
            ->assertStatus(200);

        $creatorDetail->assertJsonCount(1, 'data.status_histories')
            ->assertJsonPath('data.status_histories.0.new_status', 'pending')
            ->assertJsonMissingPath('data.sensitive_access_logs');

        // Admin timeline must ONLY contain genuine transitions in status_histories + 2 sensitive_access_logs separately
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/start-processing")->assertStatus(200);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr->id}/confirm-paid", [
            'bank_transaction_reference' => 'VCB-AUDIT-777',
        ])->assertStatus(200);

        $adminDetail = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/admin/withdrawals/{$wr->id}")
            ->assertStatus(200);

        $adminDetail->assertJsonCount(3, 'data.status_histories')
            ->assertJsonPath('data.status_histories.0.new_status', 'pending')
            ->assertJsonPath('data.status_histories.1.new_status', 'processing')
            ->assertJsonPath('data.status_histories.2.new_status', 'paid')
            ->assertJsonCount(2, 'data.sensitive_access_logs');
    }

    public function test_sensitive_access_logs_migration_rollback_works_cleanly(): void
    {
        $migration = require database_path('migrations/2026_12_01_000003_create_creator_withdrawal_sensitive_access_logs_table.php');
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('creator_withdrawal_sensitive_access_logs'));
        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('creator_withdrawal_sensitive_access_logs'));
    }
}
