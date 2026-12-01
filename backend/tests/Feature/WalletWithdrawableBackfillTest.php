<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\CoinPaymentOrder;
use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\ComicPurchase;
use App\Models\ComicRevenueDistribution;
use App\Models\CreatorWithdrawableLedger;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Contracts\ChapterUnlockServiceInterface;
use App\Services\Contracts\ComicPurchaseServiceInterface;
use App\Services\Contracts\ComicRefundServiceInterface;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WalletWithdrawableBackfillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['vip.revenue_share.creator_share_rate' => 7000]); // 70%
        config(['vip.revenue_share.denominator' => 10000]);
        config(['vip.welcome_bonus_enabled' => false]);
    }

    protected function createUser(string $role = 'reader', array $attributes = []): User
    {
        static $counter = 1;
        $counter++;

        $user = new User(array_merge([
            'name' => ucfirst($role) . " User {$counter}",
            'email' => "backfill_{$role}_{$counter}_" . uniqid() . '@test.com',
            'password' => bcrypt('password123'),
        ], $attributes));
        $user->role = $role;
        $user->is_active = $attributes['is_active'] ?? true;
        $user->save();

        return $user;
    }

    protected function createComic(User $creator, int $price = 100, array $attributes = []): Comic
    {
        static $counter = 1;
        $counter++;

        $comic = new Comic(array_merge([
            'user_id' => $creator->id,
            'title' => "Comic {$counter}",
            'slug' => "comic-bf-{$counter}-" . uniqid(),
            'cover_path' => "comics/covers/comic-{$counter}.jpg",
            'author_name' => "Author {$counter}",
            'is_vip' => true,
            'price' => $price,
            'status' => 'ongoing',
        ], $attributes));
        $comic->approval_status = $attributes['approval_status'] ?? 'approved';
        $comic->save();

        return $comic;
    }

    protected function createChapter(Comic $comic, int $price = 20): Chapter
    {
        static $counter = 1;
        $counter++;

        return Chapter::create([
            'comic_id' => $comic->id,
            'title' => "Chapter {$counter}",
            'slug' => "chapter-bf-{$counter}-" . uniqid(),
            'chapter_number' => $counter,
            'order' => $counter,
            'is_vip' => true,
            'price' => $price,
            'status' => 'published',
            'approval_status' => 'approved',
        ]);
    }

    protected function topUpUser(User $user, int $coinAmount): void
    {
        $walletService = app(WalletServiceInterface::class);
        $wallet = $walletService->getOrCreateWallet($user);

        $order = CoinPaymentOrder::create([
            'user_id' => $user->id,
            'order_code' => 'BT' . strtoupper(substr(md5(uniqid('', true)), 0, 6)),
            'package_id' => 'pkg_100',
            'coin_amount' => $coinAmount,
            'payment_amount' => $coinAmount * 1000,
            'bank_code' => 'MB',
            'bank_bin' => '970422',
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'TEST ADMIN',
            'transfer_content' => 'TEST NAPCOIN',
            'status' => CoinPaymentOrder::STATUS_PAID,
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->addMinutes(10),
            'paid_at' => now(),
        ]);

        $walletService->creditTopUp($user, $order);
        $wallet->refresh();
    }

    /**
     * Reset live Phase 2 withdrawable columns & ledgers to simulate historical pre-migration wallets.
     */
    protected function simulatePreBackfillState(): void
    {
        \Illuminate\Support\Facades\DB::table('creator_withdrawable_ledgers')->delete();
        Wallet::query()->update([
            'withdrawable_balance' => 0,
            'needs_withdrawal_reconciliation' => false,
            'reconciliation_reason' => null,
        ]);
    }

    public function test_migration_columns_table_and_rollback_work_cleanly(): void
    {
        $this->assertTrue(Schema::hasTable('creator_withdrawable_ledgers'));
        $this->assertTrue(Schema::hasColumns('wallets', [
            'withdrawable_balance',
            'needs_withdrawal_reconciliation',
            'reconciliation_reason',
        ]));
        $this->assertTrue(Schema::hasColumns('creator_withdrawable_ledgers', [
            'id',
            'wallet_id',
            'user_id',
            'coin_transaction_id',
            'type',
            'amount',
            'withdrawable_before',
            'withdrawable_after',
            'reference_type',
            'reference_id',
            'admin_id',
            'idempotency_key',
            'unique_marker',
            'metadata',
            'description',
            'created_at',
        ]));

        // Verify append-only immutability on CreatorWithdrawableLedger
        $user = $this->createUser('creator');
        $wallet = Wallet::create(['user_id' => $user->id, 'balance' => 100]);
        $ledger = CreatorWithdrawableLedger::create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->id,
            'type' => CreatorWithdrawableLedger::TYPE_BACKFILL_INITIAL,
            'amount' => 100,
            'withdrawable_before' => 0,
            'withdrawable_after' => 100,
            'unique_marker' => 'test_immutability_' . $wallet->id,
            'description' => 'Test ledger immutability',
            'created_at' => now(),
        ]);

        $updateBlocked = false;
        try {
            $ledger->update(['amount' => 200]);
        } catch (\LogicException) {
            $updateBlocked = true;
        }
        $this->assertTrue($updateBlocked);

        $deleteBlocked = false;
        try {
            $ledger->delete();
        } catch (\LogicException) {
            $deleteBlocked = true;
        }
        $this->assertTrue($deleteBlocked);

        // Verify migration rollback and re-migrate
        $migration = require base_path('database/migrations/2026_12_01_000001_add_withdrawable_tracking_to_wallets_and_create_ledger_table.php');
        $migration->down();

        $this->assertFalse(Schema::hasTable('creator_withdrawable_ledgers'));
        $this->assertFalse(Schema::hasColumn('wallets', 'withdrawable_balance'));
        $this->assertFalse(Schema::hasColumn('wallets', 'needs_withdrawal_reconciliation'));
        $this->assertFalse(Schema::hasColumn('wallets', 'reconciliation_reason'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('creator_withdrawable_ledgers'));
        $this->assertTrue(Schema::hasColumn('wallets', 'withdrawable_balance'));
    }

    public function test_backfill_wallet_with_historical_creator_revenue(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $comic = $this->createComic($creator, 100);

        $this->topUpUser($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comic);
        $this->simulatePreBackfillState();

        $creatorWallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(70, (int) $creatorWallet->balance);
        $this->assertSame(0, (int) $creatorWallet->withdrawable_balance);

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creator->id])
            ->assertExitCode(0);

        $creatorWallet->refresh();
        $this->assertSame(70, (int) $creatorWallet->balance);
        $this->assertSame(70, (int) $creatorWallet->withdrawable_balance);
        $this->assertFalse((bool) $creatorWallet->needs_withdrawal_reconciliation);

        $this->assertDatabaseHas('creator_withdrawable_ledgers', [
            'wallet_id' => $creatorWallet->id,
            'user_id' => $creator->id,
            'type' => CreatorWithdrawableLedger::TYPE_BACKFILL_INITIAL,
            'amount' => 70,
            'withdrawable_before' => 0,
            'withdrawable_after' => 70,
        ]);
    }

    public function test_backfill_wallet_with_topup_only_has_zero_withdrawable(): void
    {
        $creator = $this->createUser('creator');
        $this->topUpUser($creator, 200);

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creator->id])
            ->assertExitCode(0);

        $wallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(200, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertFalse((bool) $wallet->needs_withdrawal_reconciliation);
    }

    public function test_backfill_wallet_with_welcome_bonus_only_has_zero_withdrawable(): void
    {
        config(['vip.welcome_bonus_enabled' => true, 'vip.welcome_bonus' => 50]);
        $creator = $this->createUser('creator');
        app(WalletServiceInterface::class)->getOrCreateWallet($creator);

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creator->id])
            ->assertExitCode(0);

        $wallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(50, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertFalse((bool) $wallet->needs_withdrawal_reconciliation);
    }

    public function test_backfill_wallet_with_both_topup_and_creator_revenue_and_spending_priority(): void
    {
        // Case A: Earn 70, spend 70, then top up 100 => withdrawable MUST be 0 (not 70 or 100!)
        $creatorA = $this->createUser('creator');
        $otherCreator = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $comicA = $this->createComic($creatorA, 100); // earns 70
        $comicOther = $this->createComic($otherCreator, 70);

        $this->topUpUser($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comicA);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creatorA, $comicOther); // creatorA spends all 70 earned
        $this->topUpUser($creatorA, 100); // creatorA tops up 100
        $this->simulatePreBackfillState();

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creatorA->id])
            ->assertExitCode(0);

        $walletA = Wallet::where('user_id', $creatorA->id)->firstOrFail();
        $this->assertSame(100, (int) $walletA->balance);
        $this->assertSame(0, (int) $walletA->withdrawable_balance);

        // Case B: Top up 100 + earn 70, then spend 60 => spends from non-withdrawable 100 first, withdrawable stays 70!
        $creatorB = $this->createUser('creator');
        $comicB = $this->createComic($creatorB, 100); // earns 70
        $comicSpend = $this->createComic($otherCreator, 60);

        $this->topUpUser($creatorB, 100);
        $this->topUpUser($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comicB); // creatorB now has 100 topup + 70 revenue = 170
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creatorB, $comicSpend); // spends 60 from 100 topup
        $this->simulatePreBackfillState();

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creatorB->id])
            ->assertExitCode(0);

        $walletB = Wallet::where('user_id', $creatorB->id)->firstOrFail();
        $this->assertSame(110, (int) $walletB->balance);
        $this->assertSame(70, (int) $walletB->withdrawable_balance);
    }

    public function test_backfill_wallet_that_spent_all_creator_revenue(): void
    {
        $creator = $this->createUser('creator');
        $otherCreator = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $myComic = $this->createComic($creator, 100); // earns 70
        $otherComic = $this->createComic($otherCreator, 70);

        $this->topUpUser($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $myComic);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creator, $otherComic);
        $this->simulatePreBackfillState();

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creator->id])
            ->assertExitCode(0);

        $wallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(0, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertFalse((bool) $wallet->needs_withdrawal_reconciliation);
    }

    public function test_backfill_wallet_with_creator_clawback_and_debt(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $reader1 = $this->createUser('reader');
        $reader2 = $this->createUser('reader');

        $comic1 = $this->createComic($creator, 100); // earns 70
        $comic2 = $this->createComic($creator, 100); // earns 70

        $this->topUpUser($reader1, 100);
        $this->topUpUser($reader2, 100);

        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader1, $comic1);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader2, $comic2);

        $purchase1 = ComicPurchase::where('user_id', $reader1->id)->where('comic_id', $comic1->id)->firstOrFail();
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase1->id, 'Refund 1', $admin, null, 'purchase_id');
        $this->simulatePreBackfillState();

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creator->id])
            ->assertExitCode(0);

        $wallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(70, (int) $wallet->balance);
        $this->assertSame(70, (int) $wallet->withdrawable_balance);
        $this->assertFalse((bool) $wallet->needs_withdrawal_reconciliation);
    }

    public function test_backfill_wallet_with_refund_restore_and_repurchase_after_refund(): void
    {
        $admin = $this->createUser('admin');
        $creatorBuyer = $this->createUser('creator');
        $seller = $this->createUser('creator');
        $reader = $this->createUser('reader');

        // creatorBuyer earns 70, buys seller's comic for 70, gets refunded 70 -> restored 70!
        // Then creatorBuyer tops up 70, buys seller's comic AGAIN for 70 (using topup since wait: 70 revenue was restored, so 140 total: 70 withdrawable + 70 non-withdrawable)
        $ownComic = $this->createComic($creatorBuyer, 100); // earns 70
        $sellerComic = $this->createComic($seller, 70);

        $this->topUpUser($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $ownComic); // balance=70, withdrawable=70

        app(ComicPurchaseServiceInterface::class)->purchaseComic($creatorBuyer, $sellerComic); // spends 70 withdrawable -> balance=0, withdrawable=0
        $purchase = ComicPurchase::where('user_id', $creatorBuyer->id)->where('comic_id', $sellerComic->id)->firstOrFail();

        // Refund #1 (ComicRefundService historical style where refund_for_transaction_id is null on readerTx)
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase->transaction_id, 'First refund', $admin, null, 'transaction_id');

        // Repurchase after refund using newly topped up coins + existing restored coins:
        // At this point creatorBuyer has balance=70 (all 70 from restored withdrawable).
        // Let's also test chapter_unlock refund_restore with refund_for_transaction_id:
        $chapter = $this->createChapter($sellerComic, 20);
        app(ChapterUnlockServiceInterface::class)->unlockChapter($creatorBuyer, $chapter);
        $unlockTx = CoinTransaction::where('user_id', $creatorBuyer->id)->where('type', 'chapter_unlock')->latest('id')->firstOrFail();
        app(WalletServiceInterface::class)->refund($unlockTx->id, 'Chapter refund', null, $admin);

        // Repurchase sellerComic (costs 70 -> balance drops to 0)
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creatorBuyer, $sellerComic);
        // Top up 70, then refund the repurchase!
        $this->topUpUser($creatorBuyer, 70);
        // Note: repurchase spent 70 withdrawable before topup, so refunding repurchase restores 70 withdrawable, while topup 70 stays non-withdrawable!
        $purchase->refresh();
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase->transaction_id, 'Second refund after repurchase', $admin, null, 'transaction_id');
        $this->simulatePreBackfillState();

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creatorBuyer->id])
            ->assertExitCode(0);

        $wallet = Wallet::where('user_id', $creatorBuyer->id)->firstOrFail();
        $this->assertSame(140, (int) $wallet->balance);
        $this->assertSame(70, (int) $wallet->withdrawable_balance);
        $this->assertFalse((bool) $wallet->needs_withdrawal_reconciliation);
    }

    public function test_backfill_flags_refund_missing_original_transaction(): void
    {
        $user = $this->createUser('creator');
        $wallet = Wallet::create(['user_id' => $user->id, 'balance' => 100]);

        CoinTransaction::create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->id,
            'type' => 'refund',
            'amount' => 100,
            'balance_before' => 0,
            'balance_after' => 100,
            'reference_type' => null,
            'reference_id' => null,
            'refund_for_transaction_id' => null,
            'description' => 'Orphan refund without original tx',
            'created_at' => now(),
        ]);

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $user->id])
            ->assertExitCode(0);

        $wallet->refresh();
        $this->assertSame(100, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertTrue((bool) $wallet->needs_withdrawal_reconciliation);
        $this->assertStringContainsString('REFUND_MISSING_ORIGINAL_TRANSACTION', (string) $wallet->reconciliation_reason);
    }

    public function test_backfill_flags_broken_balance_before_after_chain(): void
    {
        $user = $this->createUser('creator');
        $wallet = Wallet::create(['user_id' => $user->id, 'balance' => 150]);

        CoinTransaction::create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->id,
            'type' => 'bank_transfer_topup',
            'amount' => 50,
            'balance_before' => 0,
            'balance_after' => 50,
            'description' => 'Topup 1',
            'created_at' => now(),
        ]);

        // Gap: balance_before is 100 instead of 50!
        CoinTransaction::create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->id,
            'type' => 'bank_transfer_topup',
            'amount' => 50,
            'balance_before' => 100,
            'balance_after' => 150,
            'description' => 'Topup 2 broken chain',
            'created_at' => now(),
        ]);

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $user->id])
            ->assertExitCode(0);

        $wallet->refresh();
        $this->assertSame(150, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertTrue((bool) $wallet->needs_withdrawal_reconciliation);
        $this->assertStringContainsString('CHAIN_INTEGRITY_MISMATCH', (string) $wallet->reconciliation_reason);
    }

    public function test_backfill_flags_mismatched_revenue_distribution(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $comic = $this->createComic($creator, 100);

        $this->topUpUser($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comic);

        // Corrupt ComicRevenueDistribution creator_amount (simulating historical inconsistency)
        ComicRevenueDistribution::where('creator_id', $creator->id)->update(['creator_amount' => 999]);

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creator->id])
            ->assertExitCode(0);

        $wallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(70, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertTrue((bool) $wallet->needs_withdrawal_reconciliation);
        $this->assertStringContainsString('REVENUE_DISTRIBUTION_MISMATCH', (string) $wallet->reconciliation_reason);
    }

    public function test_backfill_is_idempotent_when_executed_twice(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $comic = $this->createComic($creator, 100);

        $this->topUpUser($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comic);
        $this->simulatePreBackfillState();

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creator->id])
            ->assertExitCode(0);

        $wallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(70, (int) $wallet->withdrawable_balance);
        $this->assertSame(1, CreatorWithdrawableLedger::where('wallet_id', $wallet->id)->count());

        // Run a second time
        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creator->id, '--json' => true])
            ->expectsOutputToContain('"skipped_already_backfilled": 1')
            ->assertExitCode(0);

        $wallet->refresh();
        $this->assertSame(70, (int) $wallet->withdrawable_balance);
        $this->assertSame(1, CreatorWithdrawableLedger::where('wallet_id', $wallet->id)->count());
    }

    public function test_dry_run_does_not_modify_database(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $comic = $this->createComic($creator, 100);

        $this->topUpUser($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comic);
        $this->simulatePreBackfillState();

        $wallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(0, (int) $wallet->withdrawable_balance);

        $exitCode = \Illuminate\Support\Facades\Artisan::call('wallet:backfill-withdrawable', [
            '--dry-run' => true,
            '--user-id' => $creator->id,
            '--json' => true,
        ]);
        $this->assertSame(0, $exitCode);

        $output = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $this->assertIsArray($output);
        $this->assertTrue($output['dry_run']);
        $this->assertSame(70, $output['total_predicted_withdrawable']);
        $this->assertSame(1, $output['clean_wallets_count']);
        $this->assertSame(0, $output['flagged_wallets_count']);

        $wallet->refresh();
        $this->assertSame(70, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertFalse((bool) $wallet->needs_withdrawal_reconciliation);
        $this->assertSame(0, CreatorWithdrawableLedger::count());
    }

    public function test_backfill_handles_creator_debt_creation_and_recovery_and_unique_marker_constraint(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $otherCreator = $this->createUser('creator');
        $reader1 = $this->createUser('reader');
        $reader2 = $this->createUser('reader');

        $comic1 = $this->createComic($creator, 100); // earns 70
        $comic2 = $this->createComic($creator, 100); // earns 70
        $otherComic = $this->createComic($otherCreator, 70);

        $this->topUpUser($reader1, 100);
        $this->topUpUser($reader2, 100);

        // Creator earns 70, spends all 70
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader1, $comic1);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creator, $otherComic);

        // Reader1 refunds -> creator wallet balance=0, so debt_balance = 70
        $purchase1 = ComicPurchase::where('user_id', $reader1->id)->where('comic_id', $comic1->id)->firstOrFail();
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase1->transaction_id, 'Refund creating debt', $admin, null, 'transaction_id');

        // Reader2 buys comic2 (creator share = 70 -> recovers 70 debt -> netCreatorAmount = 0)
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader2, $comic2);
        $this->simulatePreBackfillState();

        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creator->id])
            ->assertExitCode(0);

        $wallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(0, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->debt_balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertFalse((bool) $wallet->needs_withdrawal_reconciliation);

        // Verify database-level unique_marker prevents duplicate backfill_initial rows
        $duplicateBlocked = false;
        try {
            CreatorWithdrawableLedger::create([
                'wallet_id' => $wallet->id,
                'user_id' => $creator->id,
                'type' => CreatorWithdrawableLedger::TYPE_BACKFILL_INITIAL,
                'amount' => 0,
                'withdrawable_before' => 0,
                'withdrawable_after' => 0,
                'unique_marker' => 'backfill_wallet_' . $wallet->id,
                'description' => 'Duplicate attempt',
                'created_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException) {
            $duplicateBlocked = true;
        }
        $this->assertTrue($duplicateBlocked);
    }

    public function test_backfill_supports_chunked_batches_and_safe_resume(): void
    {
        $reader = $this->createUser('reader');
        $this->topUpUser($reader, 500);

        $creators = [];
        for ($i = 0; $i < 4; $i++) {
            $c = $this->createUser('creator');
            $comic = $this->createComic($c, 100);
            app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comic);
            $creators[] = $c;
        }
        $this->simulatePreBackfillState();

        // Simulate partial run (only creator 0 processed first)
        $this->artisan('wallet:backfill-withdrawable', ['--user-id' => $creators[0]->id])
            ->assertExitCode(0);

        // Resume across all wallets with chunk=2
        $exitCode = \Illuminate\Support\Facades\Artisan::call('wallet:backfill-withdrawable', [
            '--chunk' => 2,
            '--json' => true,
        ]);
        $this->assertSame(0, $exitCode);

        $report = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $this->assertSame(5, $report['total_scanned']); // 4 creators + 1 reader
        $this->assertSame(1, $report['skipped_already_backfilled']);
        $this->assertSame(4, $report['clean_wallets_count']);
        $this->assertSame(0, $report['invariant_violations']);

        foreach ($creators as $c) {
            $w = Wallet::where('user_id', $c->id)->firstOrFail();
            $this->assertSame(70, (int) $w->withdrawable_balance);
            $this->assertLessThanOrEqual((int) $w->balance, (int) $w->withdrawable_balance);
        }
    }
}
