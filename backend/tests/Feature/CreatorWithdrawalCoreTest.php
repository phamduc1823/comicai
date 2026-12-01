<?php

namespace Tests\Feature;

use App\Models\CoinTransaction;
use App\Models\CreatorBankAccount;
use App\Models\CreatorWithdrawableLedger;
use App\Models\CreatorWithdrawalRequest;
use App\Models\CreatorWithdrawalStatusHistory;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CreatorWithdrawalCoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['coin.rate' => 1000]);
        config(['coin.withdrawal.min_vnd' => 50000]);
        config(['coin.withdrawal.max_pending_requests' => 3]);
    }

    protected function createUser(string $role = 'creator', bool $isActive = true): User
    {
        static $counter = 1;
        $counter++;

        $user = new User([
            'name' => ucfirst($role) . " Withdrawal {$counter}",
            'email' => "wr_{$role}_{$counter}_" . uniqid() . '@test.com',
            'password' => bcrypt('password123'),
        ]);
        $user->role = $role;
        $user->is_active = $isActive;
        $user->save();

        return $user;
    }

    protected function createCreatorWallet(User $creator, int $balance, int $withdrawableBalance, int $debtBalance = 0, bool $needsRecon = false): Wallet
    {
        return Wallet::create([
            'user_id' => $creator->id,
            'balance' => $balance,
            'withdrawable_balance' => $withdrawableBalance,
            'debt_balance' => $debtBalance,
            'needs_withdrawal_reconciliation' => $needsRecon,
            'reconciliation_reason' => $needsRecon ? 'Test mismatch' : null,
        ]);
    }

    protected function createBankAccount(User $creator, array $overrides = []): CreatorBankAccount
    {
        $res = $this->actingAs($creator, 'sanctum')
            ->postJson('/api/creator/bank-accounts', array_merge([
                'bank_name' => 'Vietcombank',
                'bank_code' => '970436',
                'account_holder_name' => 'NGUYEN VAN A',
                'account_number' => '0011001234567',
                'branch' => 'Ha Noi',
                'is_default' => true,
            ], $overrides));

        $res->assertStatus(201);

        return CreatorBankAccount::findOrFail($res->json('data.id'));
    }

    public function test_creator_can_withdraw_exact_minimum_50000_vnd(): void
    {
        $creator = $this->createUser('creator');
        $wallet = $this->createCreatorWallet($creator, 100, 100);
        $bank = $this->createBankAccount($creator);

        $res = $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'min-50k-' . uniqid())
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bank->id,
                'note' => 'Rut toi thieu 50k',
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.amount_vnd', 50000)
            ->assertJsonPath('data.amount_coin', 50)
            ->assertJsonPath('data.exchange_rate', 1000)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.can_cancel', true);

        $wallet->refresh();
        $this->assertSame(50, (int) $wallet->balance);
        $this->assertSame(50, (int) $wallet->withdrawable_balance);

        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $creator->id,
            'type' => 'withdrawal_hold',
            'amount' => 50,
            'balance_before' => 100,
            'balance_after' => 50,
        ]);

        $this->assertDatabaseHas('creator_withdrawable_ledgers', [
            'user_id' => $creator->id,
            'type' => CreatorWithdrawableLedger::TYPE_WITHDRAWAL_HOLD,
            'amount' => 50,
            'withdrawable_before' => 100,
            'withdrawable_after' => 50,
        ]);

        $this->assertDatabaseHas('creator_withdrawal_status_histories', [
            'withdrawal_request_id' => $res->json('data.id'),
            'old_status' => null,
            'new_status' => 'pending',
            'actor_id' => $creator->id,
            'actor_role' => 'creator',
        ]);
    }

    public function test_blocks_withdrawal_below_50000_vnd_or_not_multiple_of_1000(): void
    {
        $creator = $this->createUser('creator');
        $wallet = $this->createCreatorWallet($creator, 200, 200);
        $bank = $this->createBankAccount($creator);

        $this->actingAs($creator, 'sanctum')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 49000,
                'bank_account_id' => $bank->id,
            ])
            ->assertStatus(422);

        $this->actingAs($creator, 'sanctum')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50500,
                'bank_account_id' => $bank->id,
            ])
            ->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(200, (int) $wallet->balance);
        $this->assertSame(200, (int) $wallet->withdrawable_balance);
        $this->assertSame(0, CreatorWithdrawalRequest::count());
    }

    public function test_creator_can_withdraw_quick_denominations_and_custom_amount(): void
    {
        config(['coin.withdrawal.max_pending_requests' => 10]);

        $creator = $this->createUser('creator');
        $wallet = $this->createCreatorWallet($creator, 1000, 1000);
        $bank = $this->createBankAccount($creator);

        foreach ([100000, 200000, 500000, 125000] as $amountVnd) {
            $res = $this->actingAs($creator, 'sanctum')
                ->postJson('/api/creator/withdrawals', [
                    'amount_vnd' => $amountVnd,
                    'bank_account_id' => $bank->id,
                ]);

            $res->assertStatus(201)
                ->assertJsonPath('data.amount_vnd', $amountVnd)
                ->assertJsonPath('data.amount_coin', intdiv($amountVnd, 1000));
        }

        $wallet->refresh();
        // 1000 - (100 + 200 + 500 + 125) = 75
        $this->assertSame(75, (int) $wallet->balance);
        $this->assertSame(75, (int) $wallet->withdrawable_balance);
    }

    public function test_blocks_withdrawal_exceeding_withdrawable_balance_even_with_topup_coins(): void
    {
        $creator = $this->createUser('creator');
        // Total wallet = 250 (200 topup + 50 creator revenue)
        $wallet = $this->createCreatorWallet($creator, 250, 50);
        $bank = $this->createBankAccount($creator);

        $balanceRes = $this->actingAs($creator, 'sanctum')->getJson('/api/creator/withdrawals/balance');
        $balanceRes->assertStatus(200)
            ->assertJsonPath('data.wallet_balance_coins', 250)
            ->assertJsonPath('data.eligible_coins', 50)
            ->assertJsonPath('data.eligible_vnd', 50000)
            ->assertJsonPath('data.can_withdraw', true);

        // Attempt to withdraw 100,000 VND (100 coins) must fail because only 50 coins are withdrawable
        $this->actingAs($creator, 'sanctum')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 100000,
                'bank_account_id' => $bank->id,
            ])
            ->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(250, (int) $wallet->balance);
        $this->assertSame(50, (int) $wallet->withdrawable_balance);
    }

    public function test_blocks_withdrawal_when_creator_has_debt_balance(): void
    {
        $creator = $this->createUser('creator');
        $this->createCreatorWallet($creator, 100, 100, debtBalance: 20);
        $bank = $this->createBankAccount($creator);

        $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/withdrawals/balance')
            ->assertStatus(200)
            ->assertJsonPath('data.can_withdraw', false)
            ->assertJsonPath('data.eligible_coins', 0);

        $this->actingAs($creator, 'sanctum')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bank->id,
            ])
            ->assertStatus(422);
    }

    public function test_blocks_withdrawal_when_wallet_needs_reconciliation(): void
    {
        $creator = $this->createUser('creator');
        $this->createCreatorWallet($creator, 100, 100, debtBalance: 0, needsRecon: true);
        $bank = $this->createBankAccount($creator);

        $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/withdrawals/balance')
            ->assertStatus(200)
            ->assertJsonPath('data.can_withdraw', false)
            ->assertJsonPath('data.needs_withdrawal_reconciliation', true);

        $this->actingAs($creator, 'sanctum')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bank->id,
            ])
            ->assertStatus(422);
    }

    public function test_creator_can_cancel_pending_request_and_cannot_refund_twice(): void
    {
        $creator = $this->createUser('creator');
        $wallet = $this->createCreatorWallet($creator, 150, 100);
        $bank = $this->createBankAccount($creator);

        $createRes = $this->actingAs($creator, 'sanctum')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 100000,
                'bank_account_id' => $bank->id,
            ]);
        $createRes->assertStatus(201);
        $reqId = $createRes->json('data.id');

        $wallet->refresh();
        $this->assertSame(50, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);

        $cancelRes = $this->actingAs($creator, 'sanctum')
            ->postJson("/api/creator/withdrawals/{$reqId}/cancel", [
                'reason' => 'Doi y khong rut nua',
            ]);

        $cancelRes->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.can_cancel', false);

        $wallet->refresh();
        $this->assertSame(150, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);

        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $creator->id,
            'type' => 'withdrawal_refund',
            'amount' => 100,
            'balance_before' => 50,
            'balance_after' => 150,
        ]);

        $this->assertDatabaseHas('creator_withdrawable_ledgers', [
            'user_id' => $creator->id,
            'type' => CreatorWithdrawableLedger::TYPE_WITHDRAWAL_REFUND,
            'amount' => 100,
            'withdrawable_before' => 0,
            'withdrawable_after' => 100,
        ]);

        // Cancelling a second time must fail with 422 and NOT refund coins twice
        $this->actingAs($creator, 'sanctum')
            ->postJson("/api/creator/withdrawals/{$reqId}/cancel")
            ->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(150, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);
    }

    public function test_creator_cannot_cancel_processing_withdrawal_request(): void
    {
        $creator = $this->createUser('creator');
        $wallet = $this->createCreatorWallet($creator, 100, 100);
        $bank = $this->createBankAccount($creator);

        $createRes = $this->actingAs($creator, 'sanctum')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bank->id,
            ]);
        $reqId = $createRes->json('data.id');

        // Simulate transition to processing
        CreatorWithdrawalRequest::where('id', $reqId)->update(['status' => 'processing']);

        $this->actingAs($creator, 'sanctum')
            ->postJson("/api/creator/withdrawals/{$reqId}/cancel")
            ->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(50, (int) $wallet->balance);
        $this->assertSame(50, (int) $wallet->withdrawable_balance);
    }

    public function test_ownership_authorization_and_client_spoofing_protection(): void
    {
        $creator1 = $this->createUser('creator');
        $creator2 = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $this->createCreatorWallet($creator1, 100, 100);
        $this->createCreatorWallet($creator2, 100, 100);
        $bank1 = $this->createBankAccount($creator1);

        $createRes = $this->actingAs($creator1, 'sanctum')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bank1->id,
            ]);
        $req1Id = $createRes->json('data.id');

        // Creator 2 cannot view or cancel Creator 1's request or use Creator 1's bank account
        $this->actingAs($creator2, 'sanctum')->getJson("/api/creator/withdrawals/{$req1Id}")->assertStatus(404);
        $this->actingAs($creator2, 'sanctum')->postJson("/api/creator/withdrawals/{$req1Id}/cancel")->assertStatus(404);
        $this->actingAs($creator2, 'sanctum')->getJson("/api/creator/bank-accounts/{$bank1->id}")->assertStatus(404);
        $this->actingAs($creator2, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 50000,
            'bank_account_id' => $bank1->id,
        ])->assertStatus(404);

        // Reader cannot access creator withdrawal endpoints
        $this->actingAs($reader, 'sanctum')->getJson('/api/creator/withdrawals/balance')->assertStatus(403);
        $this->actingAs($reader, 'sanctum')->getJson('/api/creator/bank-accounts')->assertStatus(403);

        // Client cannot spoof user_id, amount_coin, or status
        $this->actingAs($creator1, 'sanctum')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bank1->id,
                'user_id' => $creator2->id,
                'amount_coin' => 1,
                'status' => 'paid',
            ])
            ->assertStatus(422);
    }

    public function test_idempotency_key_prevents_duplicate_withdrawals(): void
    {
        $creator = $this->createUser('creator');
        $wallet = $this->createCreatorWallet($creator, 200, 200);
        $bank = $this->createBankAccount($creator);

        $idemKey = 'idem-wr-' . uniqid();

        $res1 = $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', $idemKey)
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 100000,
                'bank_account_id' => $bank->id,
            ]);
        $res1->assertStatus(201);

        $res2 = $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', $idemKey)
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 100000,
                'bank_account_id' => $bank->id,
            ]);
        $res2->assertStatus(201);
        $this->assertSame($res1->json('data.withdrawal_code'), $res2->json('data.withdrawal_code'));

        // Reusing same key with different amount must fail
        $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', $idemKey)
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bank->id,
            ])
            ->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(100, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);
        $this->assertSame(1, CreatorWithdrawalRequest::where('user_id', $creator->id)->count());
    }

    public function test_two_requests_cannot_exceed_withdrawable_balance(): void
    {
        $creator = $this->createUser('creator');
        $wallet = $this->createCreatorWallet($creator, 100, 100);
        $bank = $this->createBankAccount($creator);

        $res1 = $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'req-1-' . uniqid())
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 60000,
                'bank_account_id' => $bank->id,
            ]);
        $res1->assertStatus(201);

        $res2 = $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'req-2-' . uniqid())
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 60000,
                'bank_account_id' => $bank->id,
            ]);
        $res2->assertStatus(422);

        $wallet->refresh();
        $this->assertSame(40, (int) $wallet->balance);
        $this->assertSame(40, (int) $wallet->withdrawable_balance);
        $this->assertSame(1, CreatorWithdrawalRequest::where('user_id', $creator->id)->count());
    }

    public function test_account_number_encryption_masking_and_immutable_bank_snapshot(): void
    {
        $creator = $this->createUser('creator');
        $this->createCreatorWallet($creator, 200, 200);

        $qrFile = UploadedFile::fake()->image('my_qr.png', 200, 200);
        $bankRes = $this->actingAs($creator, 'sanctum')
            ->post('/api/creator/bank-accounts', [
                'bank_name' => 'Vietcombank',
                'bank_code' => '970436',
                'account_holder_name' => 'NGUYEN VAN A',
                'account_number' => '0011009998888',
                'branch' => 'Hoan Kiem',
                'is_default' => true,
                'qr_image' => $qrFile,
            ]);
        $bankRes->assertStatus(201);
        $bankId = $bankRes->json('data.id');

        // Raw DB must NOT contain plaintext account number
        $rawBank = DB::table('creator_bank_accounts')->where('id', $bankId)->first();
        $this->assertNotSame('0011009998888', $rawBank->account_number_encrypted);
        $this->assertStringNotContainsString('0011009998888', $rawBank->account_number_encrypted);
        $this->assertSame('8888', $rawBank->account_number_last4);

        // List endpoint must NOT expose full account_number, only masked
        $listRes = $this->actingAs($creator, 'sanctum')->getJson('/api/creator/bank-accounts');
        $listRes->assertStatus(200)
            ->assertJsonPath('data.0.account_number_masked', '******8888')
            ->assertJsonMissingPath('data.0.account_number')
            ->assertJsonMissingPath('data.0.account_number_encrypted');

        // Create withdrawal request
        $wrRes = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 100000,
            'bank_account_id' => $bankId,
        ]);
        // Withdrawal create response MUST NOT expose plaintext account_number, encrypted value, private path, or metadata
        $wrRes->assertStatus(201)
            ->assertJsonPath('data.account_number_masked', '******8888')
            ->assertJsonMissingPath('data.account_number')
            ->assertJsonMissingPath('data.account_number_encrypted')
            ->assertJsonMissingPath('data.qr_image_path')
            ->assertJsonMissingPath('data.metadata')
            ->assertJsonMissingPath('data.sensitive_access_logs')
            ->assertJsonMissingPath('data.status_histories.0.metadata');
        $this->assertStringNotContainsString('0011009998888', (string) $wrRes->getContent());
        $wrId = $wrRes->json('data.id');

        $rawWr = DB::table('creator_withdrawal_requests')->where('id', $wrId)->first();
        $this->assertNotSame('0011009998888', $rawWr->account_number_encrypted);
        $this->assertStringNotContainsString('0011009998888', $rawWr->account_number_encrypted);

        // Owner CAN still retrieve plaintext account_number on their bank-account edit endpoint (not withdrawal detail)
        $this->actingAs($creator, 'sanctum')->getJson("/api/creator/bank-accounts/{$bankId}")
            ->assertStatus(200)
            ->assertJsonPath('data.account_number', '0011009998888');

        // Creator updates and then deletes the bank account
        $this->actingAs($creator, 'sanctum')->putJson("/api/creator/bank-accounts/{$bankId}", [
            'bank_name' => 'MBBank',
            'account_holder_name' => 'TRAN VAN B',
            'account_number' => '9999888877771',
        ])->assertStatus(200);

        $this->actingAs($creator, 'sanctum')->deleteJson("/api/creator/bank-accounts/{$bankId}")->assertStatus(200);

        // Past withdrawal request snapshot MUST remain 100% immutable (masked only in API) and QR still accessible
        $detailRes = $this->actingAs($creator, 'sanctum')->getJson("/api/creator/withdrawals/{$wrId}");
        $detailRes->assertStatus(200)
            ->assertJsonPath('data.bank_name', 'Vietcombank')
            ->assertJsonPath('data.bank_code', '970436')
            ->assertJsonPath('data.account_holder_name', 'NGUYEN VAN A')
            ->assertJsonPath('data.account_number_masked', '******8888')
            ->assertJsonPath('data.account_number_last4', '8888')
            ->assertJsonPath('data.branch', 'Hoan Kiem')
            ->assertJsonPath('data.has_qr_image', true)
            ->assertJsonPath('data.bank_account_id', null)
            ->assertJsonMissingPath('data.account_number')
            ->assertJsonMissingPath('data.account_number_encrypted')
            ->assertJsonMissingPath('data.qr_image_path')
            ->assertJsonMissingPath('data.metadata')
            ->assertJsonMissingPath('data.sensitive_access_logs')
            ->assertJsonMissingPath('data.status_histories.0.metadata');
        $this->assertStringNotContainsString('0011009998888', (string) $detailRes->getContent());

        // DB snapshot still retains encrypted full account number for Admin reveal
        $admin = $this->createUser('admin');
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wrId}/reveal-bank-account", [
            'reason' => 'Doi soat snapshot ngan hang sau khi creator xoa bank account',
        ])->assertStatus(200)->assertJsonPath('data.account_number', '0011009998888');

        $this->actingAs($creator, 'sanctum')->get("/api/creator/withdrawals/{$wrId}/qr")->assertStatus(200);

        // Withdrawal list endpoint must NOT expose full account_number or encrypted/private fields
        $wrListRes = $this->actingAs($creator, 'sanctum')->getJson('/api/creator/withdrawals');
        $wrListRes->assertStatus(200)
            ->assertJsonPath('data.0.account_number_masked', '******8888')
            ->assertJsonMissingPath('data.0.account_number')
            ->assertJsonMissingPath('data.0.account_number_encrypted')
            ->assertJsonMissingPath('data.0.qr_image_path');
        $this->assertStringNotContainsString('0011009998888', (string) $wrListRes->getContent());
    }

    public function test_qr_upload_validation_access_control_and_single_default_bank_account(): void
    {
        $creator1 = $this->createUser('creator');
        $creator2 = $this->createUser('creator');
        $reader = $this->createUser('reader');

        // Disguised non-image upload must fail 422
        $fakeScript = UploadedFile::fake()->createWithContent('evil.png', '<?php echo "hack"; ?>');
        $this->actingAs($creator1, 'sanctum')
            ->post('/api/creator/bank-accounts', [
                'bank_name' => 'Techcombank',
                'account_holder_name' => 'NGUYEN VAN A',
                'account_number' => '1903000111222',
                'qr_image' => $fakeScript,
            ])
            ->assertStatus(422);

        // Valid QR upload
        $qr = UploadedFile::fake()->image('qr.png', 150, 150);
        $b1 = $this->actingAs($creator1, 'sanctum')
            ->post('/api/creator/bank-accounts', [
                'bank_name' => 'Techcombank',
                'account_holder_name' => 'NGUYEN VAN A',
                'account_number' => '1903000111222',
                'qr_image' => $qr,
            ]);
        $b1->assertStatus(201)->assertJsonPath('data.is_default', true);
        $b1Id = $b1->json('data.id');

        // Owner can view QR; other creator gets 404; reader gets 403
        $this->actingAs($creator1, 'sanctum')->get("/api/creator/bank-accounts/{$b1Id}/qr")->assertStatus(200);
        $this->actingAs($creator2, 'sanctum')->get("/api/creator/bank-accounts/{$b1Id}/qr")->assertStatus(404);
        $this->actingAs($reader, 'sanctum')->get("/api/creator/bank-accounts/{$b1Id}/qr")->assertStatus(403);

        // Create second bank account and set as default -> first must automatically lose default
        $b2 = $this->createBankAccount($creator1, [
            'bank_name' => 'ACB',
            'account_number' => '888877776666',
            'is_default' => false,
        ]);
        $this->assertFalse((bool) $b2->is_default);

        $this->actingAs($creator1, 'sanctum')->putJson("/api/creator/bank-accounts/{$b2->id}/default")
            ->assertStatus(200)
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse((bool) CreatorBankAccount::findOrFail($b1Id)->is_default);
        $this->assertNull(CreatorBankAccount::findOrFail($b1Id)->default_slot);
        $this->assertTrue((bool) CreatorBankAccount::findOrFail($b2->id)->is_default);
        $this->assertSame(1, CreatorBankAccount::findOrFail($b2->id)->default_slot);
    }

    public function test_status_history_is_append_only_immutable(): void
    {
        $creator = $this->createUser('creator');
        $this->createCreatorWallet($creator, 100, 100);
        $bank = $this->createBankAccount($creator);

        $res = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 50000,
            'bank_account_id' => $bank->id,
        ]);
        $history = CreatorWithdrawalStatusHistory::where('withdrawal_request_id', $res->json('data.id'))->firstOrFail();

        $updateBlocked = false;
        try {
            $history->update(['new_status' => 'paid']);
        } catch (\LogicException) {
            $updateBlocked = true;
        }
        $this->assertTrue($updateBlocked);

        $deleteBlocked = false;
        try {
            $history->delete();
        } catch (\LogicException) {
            $deleteBlocked = true;
        }
        $this->assertTrue($deleteBlocked);
    }

    public function test_inactive_creator_is_blocked_and_phase3_migration_rollback_works_cleanly(): void
    {
        $inactiveCreator = $this->createUser('creator', isActive: false);
        $this->createCreatorWallet($inactiveCreator, 100, 100);

        $this->actingAs($inactiveCreator, 'sanctum')
            ->getJson('/api/creator/withdrawals/balance')
            ->assertStatus(403);

        $migration = require base_path('database/migrations/2026_12_01_000002_create_creator_withdrawal_tables.php');
        $migration->down();

        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('creator_withdrawal_status_histories'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('creator_withdrawal_requests'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('creator_bank_accounts'));

        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('creator_withdrawal_status_histories'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('creator_withdrawal_requests'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('creator_bank_accounts'));
    }

    public function test_qr_lifecycle_replace_remove_delete_bank_account_preserves_withdrawal_snapshot_qr(): void
    {
        $creator = $this->createUser('creator');
        $this->createCreatorWallet($creator, 200, 200);

        $qr1 = UploadedFile::fake()->image('qr1.png', 100, 100);
        $bRes = $this->actingAs($creator, 'sanctum')->post('/api/creator/bank-accounts', [
            'bank_name' => 'Vietcombank',
            'account_holder_name' => 'NGUYEN VAN A',
            'account_number' => '0011001122334',
            'is_default' => true,
            'qr_image' => $qr1,
        ]);
        $bRes->assertStatus(201);
        $bankId = $bRes->json('data.id');
        $bankQrPath1 = CreatorBankAccount::findOrFail($bankId)->qr_image_path;

        // Create withdrawal request -> creates independent snapshot QR file
        $wrRes = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 100000,
            'bank_account_id' => $bankId,
        ]);
        $wrRes->assertStatus(201);
        $wrId = $wrRes->json('data.id');
        $snapshotQrPath = CreatorWithdrawalRequest::findOrFail($wrId)->qr_image_path;

        $this->assertNotNull($snapshotQrPath);
        $this->assertNotSame($bankQrPath1, $snapshotQrPath);
        Storage::disk('local')->assertExists($snapshotQrPath);

        // 1. Replace QR on bank account with QR2 -> old bank QR1 deleted, snapshot QR untouched
        $qr2 = UploadedFile::fake()->image('qr2.png', 120, 120);
        $this->actingAs($creator, 'sanctum')->post("/api/creator/bank-accounts/{$bankId}", [
            'qr_image' => $qr2,
        ])->assertStatus(200);

        $bankQrPath2 = CreatorBankAccount::findOrFail($bankId)->qr_image_path;
        Storage::disk('local')->assertMissing($bankQrPath1);
        Storage::disk('local')->assertExists($bankQrPath2);
        Storage::disk('local')->assertExists($snapshotQrPath);
        $this->actingAs($creator, 'sanctum')->get("/api/creator/withdrawals/{$wrId}/qr")->assertStatus(200);

        // 2. Remove QR from bank account -> QR2 deleted, snapshot QR still exists & streams 200
        $this->actingAs($creator, 'sanctum')->putJson("/api/creator/bank-accounts/{$bankId}", [
            'remove_qr' => true,
        ])->assertStatus(200);
        Storage::disk('local')->assertMissing($bankQrPath2);
        Storage::disk('local')->assertExists($snapshotQrPath);
        $this->actingAs($creator, 'sanctum')->get("/api/creator/withdrawals/{$wrId}/qr")->assertStatus(200);

        // 3. Delete bank account -> snapshot QR STILL exists & streams 200
        $this->actingAs($creator, 'sanctum')->deleteJson("/api/creator/bank-accounts/{$bankId}")->assertStatus(200);
        Storage::disk('local')->assertExists($snapshotQrPath);
        $this->actingAs($creator, 'sanctum')->get("/api/creator/withdrawals/{$wrId}/qr")->assertStatus(200);
    }

    public function test_withdrawal_creation_does_not_store_broken_qr_path_when_bank_qr_file_missing(): void
    {
        $creator = $this->createUser('creator');
        $this->createCreatorWallet($creator, 100, 100);
        $qr = UploadedFile::fake()->image('qr.png', 100, 100);

        $bRes = $this->actingAs($creator, 'sanctum')->post('/api/creator/bank-accounts', [
            'bank_name' => 'ACB',
            'account_holder_name' => 'NGUYEN VAN A',
            'account_number' => '1234567890',
            'qr_image' => $qr,
        ]);
        $bank = CreatorBankAccount::findOrFail($bRes->json('data.id'));

        // Simulate missing physical file on disk
        Storage::disk('local')->delete($bank->qr_image_path);

        $wrRes = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 50000,
            'bank_account_id' => $bank->id,
        ]);
        $wrRes->assertStatus(201)
            ->assertJsonPath('data.has_qr_image', false)
            ->assertJsonPath('data.qr_image_url', null);
    }

    public function test_create_withdrawal_mid_transaction_failure_rolls_back_wallet_ledgers_and_snapshot_qr(): void
    {
        $creator = $this->createUser('creator');
        $wallet = $this->createCreatorWallet($creator, 100, 100);
        $qr = UploadedFile::fake()->image('qr.png', 100, 100);

        $bRes = $this->actingAs($creator, 'sanctum')->post('/api/creator/bank-accounts', [
            'bank_name' => 'VietinBank',
            'account_holder_name' => 'NGUYEN VAN A',
            'account_number' => '1090011223344',
            'qr_image' => $qr,
        ]);
        $bankId = $bRes->json('data.id');

        // Inject failure at final step (CreatorWithdrawalStatusHistory::creating)
        CreatorWithdrawalStatusHistory::creating(function () {
            throw new \RuntimeException('Simulated failure before commit');
        });

        try {
            $res = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bankId,
            ]);
            $res->assertStatus(500);
        } finally {
            CreatorWithdrawalStatusHistory::flushEventListeners();
            CreatorWithdrawalStatusHistory::clearBootedModels();
        }

        // Verify complete rollback across all tables and private QR snapshot cleanup
        $wallet->refresh();
        $this->assertSame(100, (int) $wallet->balance);
        $this->assertSame(100, (int) $wallet->withdrawable_balance);
        $this->assertSame(0, CoinTransaction::where('user_id', $creator->id)->count());
        $this->assertSame(0, CreatorWithdrawalRequest::where('user_id', $creator->id)->count());
        $this->assertSame(0, CreatorWithdrawableLedger::where('user_id', $creator->id)->count());
        $this->assertSame([], Storage::disk('local')->files("creator_withdrawal_qr/{$creator->id}"));
    }

    public function test_cancel_withdrawal_mid_transaction_failure_rolls_back_atomically(): void
    {
        $creator = $this->createUser('creator');
        $wallet = $this->createCreatorWallet($creator, 100, 100);
        $bank = $this->createBankAccount($creator);

        $wrRes = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 50000,
            'bank_account_id' => $bank->id,
        ]);
        $wrRes->assertStatus(201);
        $wrId = $wrRes->json('data.id');

        // Inject failure after refund wallet/tx/status update, right at history creation
        CreatorWithdrawalStatusHistory::creating(function () {
            throw new \RuntimeException('Simulated cancel failure before commit');
        });

        try {
            $cancelRes = $this->actingAs($creator, 'sanctum')->postJson("/api/creator/withdrawals/{$wrId}/cancel");
            $cancelRes->assertStatus(500);
        } finally {
            CreatorWithdrawalStatusHistory::flushEventListeners();
            CreatorWithdrawalStatusHistory::clearBootedModels();
        }

        // Verify complete atomic rollback: balance stays held at 50, status stays pending, no refund tx/ledger
        $wallet->refresh();
        $wr = CreatorWithdrawalRequest::findOrFail($wrId);
        $this->assertSame(50, (int) $wallet->balance);
        $this->assertSame(50, (int) $wallet->withdrawable_balance);
        $this->assertSame('pending', $wr->status);
        $this->assertNull($wr->refund_transaction_id);
        $this->assertNull($wr->cancelled_at);
        $this->assertSame(0, CoinTransaction::where('user_id', $creator->id)->where('type', 'withdrawal_refund')->count());
        $this->assertSame(0, CreatorWithdrawableLedger::where('user_id', $creator->id)->where('type', CreatorWithdrawableLedger::TYPE_WITHDRAWAL_REFUND)->count());
    }

    public function test_idempotency_key_mismatch_with_different_note_is_rejected(): void
    {
        $creator = $this->createUser('creator');
        $this->createCreatorWallet($creator, 200, 200);
        $bank = $this->createBankAccount($creator);

        $key = 'idem-note-check-' . uniqid();
        $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', $key)
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bank->id,
                'note' => 'First note',
            ])
            ->assertStatus(201);

        // Same key with different note must be rejected with 422
        $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', $key)
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bank->id,
                'note' => 'Different note',
            ])
            ->assertStatus(422);
    }
}
