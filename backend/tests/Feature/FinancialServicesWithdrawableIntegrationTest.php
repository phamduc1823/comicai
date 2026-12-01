<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\CoinPaymentOrder;
use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\ComicPurchase;
use App\Models\CreatorWithdrawableLedger;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Contracts\ChapterUnlockServiceInterface;
use App\Services\Contracts\ComicPurchaseServiceInterface;
use App\Services\Contracts\ComicRefundServiceInterface;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialServicesWithdrawableIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['vip.revenue_share.creator_share_rate' => 7000]); // 70%
        config(['vip.revenue_share.denominator' => 10000]);
        config(['vip.welcome_bonus_enabled' => true]);
        config(['vip.welcome_bonus' => 50]);
    }

    protected function createUser(string $role = 'reader', array $attributes = []): User
    {
        static $counter = 1;
        $counter++;

        $user = new User(array_merge([
            'name' => ucfirst($role) . " Phase2 {$counter}",
            'email' => "p2_{$role}_{$counter}_" . uniqid() . '@test.com',
            'password' => bcrypt('password123'),
        ], $attributes));
        $user->role = $role;
        $user->is_active = $attributes['is_active'] ?? true;
        $user->save();

        return $user;
    }

    protected function createComic(User $creator, int $price = 100): Comic
    {
        static $counter = 1;
        $counter++;

        $comic = new Comic([
            'user_id' => $creator->id,
            'title' => "Phase2 Comic {$counter}",
            'slug' => "p2-comic-{$counter}-" . uniqid(),
            'cover_path' => "comics/covers/p2-{$counter}.jpg",
            'author_name' => "Author {$counter}",
            'is_vip' => true,
            'price' => $price,
            'status' => 'ongoing',
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        return $comic;
    }

    protected function createChapter(Comic $comic, int $price = 20): Chapter
    {
        static $counter = 1;
        $counter++;

        return Chapter::create([
            'comic_id' => $comic->id,
            'title' => "Phase2 Chapter {$counter}",
            'slug' => "p2-chapter-{$counter}-" . uniqid(),
            'chapter_number' => $counter,
            'order' => $counter,
            'is_vip' => true,
            'price' => $price,
            'status' => 'published',
            'approval_status' => 'approved',
        ]);
    }

    protected function topUp(User $user, int $coins): Wallet
    {
        $walletService = app(WalletServiceInterface::class);
        $wallet = $walletService->getOrCreateWallet($user);

        $order = CoinPaymentOrder::create([
            'user_id' => $user->id,
            'order_code' => 'BT' . strtoupper(substr(md5(uniqid('', true)), 0, 6)),
            'package_id' => 'pkg_100',
            'coin_amount' => $coins,
            'payment_amount' => $coins * 1000,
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

        return $wallet->fresh();
    }

    protected function assertWalletInvariant(Wallet $wallet): void
    {
        $wallet->refresh();
        $this->assertGreaterThanOrEqual(0, (int) $wallet->withdrawable_balance);
        $this->assertLessThanOrEqual((int) $wallet->balance, (int) $wallet->withdrawable_balance);

        // Verify CreatorWithdrawableLedger sum and sequential continuity match wallet.withdrawable_balance
        $ledgers = CreatorWithdrawableLedger::where('wallet_id', $wallet->id)
            ->orderBy('id', 'asc')
            ->get();

        $creditTypes = [
            CreatorWithdrawableLedger::TYPE_BACKFILL_INITIAL,
            CreatorWithdrawableLedger::TYPE_EARNING_CREDIT,
            CreatorWithdrawableLedger::TYPE_REFUND_RESTORE,
            CreatorWithdrawableLedger::TYPE_WITHDRAWAL_REFUND,
        ];
        $debitTypes = [
            CreatorWithdrawableLedger::TYPE_SPENDING_DEBIT,
            CreatorWithdrawableLedger::TYPE_CLAWBACK_DEBIT,
            CreatorWithdrawableLedger::TYPE_WITHDRAWAL_HOLD,
        ];

        $running = 0;
        foreach ($ledgers as $entry) {
            $this->assertSame($running, (int) $entry->withdrawable_before);
            if (in_array($entry->type, $creditTypes, true)) {
                $running += (int) $entry->amount;
            } elseif (in_array($entry->type, $debitTypes, true)) {
                $running -= (int) $entry->amount;
            }
            $this->assertSame($running, (int) $entry->withdrawable_after);
        }

        $this->assertSame((int) $wallet->withdrawable_balance, $running);
    }

    public function test_welcome_bonus_and_topup_do_not_increase_withdrawable_balance(): void
    {
        $creator = $this->createUser('creator');
        $wallet = app(WalletServiceInterface::class)->getOrCreateWallet($creator);

        $this->assertSame(50, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);

        $wallet = $this->topUp($creator, 200);
        $this->assertSame(250, (int) $wallet->balance);
        $this->assertSame(0, (int) $wallet->withdrawable_balance);
        $this->assertSame(0, CreatorWithdrawableLedger::where('wallet_id', $wallet->id)->count());
        $this->assertWalletInvariant($wallet);
    }

    public function test_creator_revenue_after_debt_recovery_credits_only_net_amount_to_withdrawable(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $otherCreator = $this->createUser('creator');
        $reader1 = $this->createUser('reader');
        $reader2 = $this->createUser('reader');

        config(['vip.welcome_bonus_enabled' => false]);

        $comic1 = $this->createComic($creator, 100); // share 70
        $comic2 = $this->createComic($creator, 200); // share 140
        $otherComic = $this->createComic($otherCreator, 70);

        $this->topUp($reader1, 100);
        $this->topUp($reader2, 200);

        // Creator earns 70 and spends all 70
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader1, $comic1);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creator, $otherComic);

        // Reader1 refunds -> creator incurs 70 debt
        $purchase1 = ComicPurchase::where('user_id', $reader1->id)->where('comic_id', $comic1->id)->firstOrFail();
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase1->id, 'Refund creating debt', $admin, null, 'purchase_id');

        $creatorWallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(0, (int) $creatorWallet->balance);
        $this->assertSame(0, (int) $creatorWallet->withdrawable_balance);
        $this->assertSame(70, (int) $creatorWallet->debt_balance);

        // Reader2 buys comic2 (creator share = 140; 70 recovers debt, 70 net credited)
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader2, $comic2);

        $creatorWallet->refresh();
        $this->assertSame(70, (int) $creatorWallet->balance);
        $this->assertSame(70, (int) $creatorWallet->withdrawable_balance);
        $this->assertSame(0, (int) $creatorWallet->debt_balance);
        $this->assertWalletInvariant($creatorWallet);

        $earningLedger = CreatorWithdrawableLedger::where('wallet_id', $creatorWallet->id)
            ->where('type', CreatorWithdrawableLedger::TYPE_EARNING_CREDIT)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(70, (int) $earningLedger->amount);
        $this->assertSame(0, (int) $earningLedger->withdrawable_before);
        $this->assertSame(70, (int) $earningLedger->withdrawable_after);
    }

    public function test_consumption_waterfall_spends_non_withdrawable_before_withdrawable(): void
    {
        config(['vip.welcome_bonus_enabled' => false]);

        $creator = $this->createUser('creator');
        $otherCreator = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $myComic = $this->createComic($creator, 100); // earns 70 withdrawable
        $comic1 = $this->createComic($otherCreator, 60);
        $comic2 = $this->createComic($otherCreator, 80);

        $this->topUp($reader, 100);
        $this->topUp($creator, 100); // non-withdrawable = 100
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $myComic); // balance = 170, withdrawable = 70

        // 1. Spend 60 (fully covered by 100 non-withdrawable)
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creator, $comic1);
        $wallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(110, (int) $wallet->balance);
        $this->assertSame(70, (int) $wallet->withdrawable_balance);
        $this->assertSame(0, CreatorWithdrawableLedger::where('wallet_id', $wallet->id)->where('type', CreatorWithdrawableLedger::TYPE_SPENDING_DEBIT)->count());

        // 2. Spend 80 (40 non-withdrawable left + 40 from withdrawable)
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creator, $comic2);
        $wallet->refresh();
        $this->assertSame(30, (int) $wallet->balance);
        $this->assertSame(30, (int) $wallet->withdrawable_balance);
        $this->assertWalletInvariant($wallet);

        $spendLedger = CreatorWithdrawableLedger::where('wallet_id', $wallet->id)
            ->where('type', CreatorWithdrawableLedger::TYPE_SPENDING_DEBIT)
            ->firstOrFail();
        $this->assertSame(40, (int) $spendLedger->amount);
        $this->assertSame(70, (int) $spendLedger->withdrawable_before);
        $this->assertSame(30, (int) $spendLedger->withdrawable_after);
    }

    public function test_creator_clawback_debits_withdrawable_without_going_negative(): void
    {
        config(['vip.welcome_bonus_enabled' => false]);

        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $otherCreator = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $comic = $this->createComic($creator, 100); // earns 70
        $otherComic = $this->createComic($otherCreator, 50);

        $this->topUp($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comic); // creator: balance=70, withdrawable=70

        // Creator spends 50 -> balance=20, withdrawable=20
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creator, $otherComic);
        // Creator tops up 30 -> balance=50, withdrawable=20 (non-withdrawable=30)
        $this->topUp($creator, 30);

        // Refund comic (clawback = min(70, 50) = 50 -> balance=0, withdrawable=0, debt=20)
        $purchase = ComicPurchase::where('user_id', $reader->id)->where('comic_id', $comic->id)->firstOrFail();
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase->id, 'Clawback test', $admin, null, 'purchase_id');

        $creatorWallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(0, (int) $creatorWallet->balance);
        $this->assertSame(0, (int) $creatorWallet->withdrawable_balance);
        $this->assertSame(20, (int) $creatorWallet->debt_balance);
        $this->assertWalletInvariant($creatorWallet);

        $clawbackLedger = CreatorWithdrawableLedger::where('wallet_id', $creatorWallet->id)
            ->where('type', CreatorWithdrawableLedger::TYPE_CLAWBACK_DEBIT)
            ->firstOrFail();
        $this->assertSame(20, (int) $clawbackLedger->amount);
        $this->assertSame(20, (int) $clawbackLedger->withdrawable_before);
        $this->assertSame(0, (int) $clawbackLedger->withdrawable_after);
    }

    public function test_refund_restore_and_cannot_refund_or_restore_multiple_times(): void
    {
        config(['vip.welcome_bonus_enabled' => false]);

        $admin = $this->createUser('admin');
        $creatorBuyer = $this->createUser('creator');
        $seller = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $ownComic = $this->createComic($creatorBuyer, 100); // earns 70 withdrawable
        $sellerComic = $this->createComic($seller, 100);

        $this->topUp($reader, 100);
        $this->topUp($creatorBuyer, 30); // balance=30, withdrawable=0
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $ownComic); // creatorBuyer: balance=100, withdrawable=70

        // Buy sellerComic for 100: consumes 30 non-withdrawable + 70 withdrawable
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creatorBuyer, $sellerComic);

        $buyerWallet = Wallet::where('user_id', $creatorBuyer->id)->firstOrFail();
        $this->assertSame(0, (int) $buyerWallet->balance);
        $this->assertSame(0, (int) $buyerWallet->withdrawable_balance);

        $purchase = ComicPurchase::where('user_id', $creatorBuyer->id)->where('comic_id', $sellerComic->id)->firstOrFail();
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase->id, 'Refund comic', $admin, null, 'purchase_id');

        $buyerWallet->refresh();
        $this->assertSame(100, (int) $buyerWallet->balance);
        $this->assertSame(70, (int) $buyerWallet->withdrawable_balance); // ONLY 70 restored! 30 stays non-withdrawable
        $this->assertWalletInvariant($buyerWallet);

        // Verify refund_for_transaction_id is set on the refund CoinTransaction
        $refundTx = CoinTransaction::where('id', $purchase->fresh()->refund_transaction_id)->firstOrFail();
        $this->assertSame((int) $purchase->transaction_id, (int) $refundTx->refund_for_transaction_id);

        // Second refund attempt must fail and NOT restore again
        $res = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Double refund attempt',
        ]);
        $res->assertStatus(422);

        $buyerWallet->refresh();
        $this->assertSame(100, (int) $buyerWallet->balance);
        $this->assertSame(70, (int) $buyerWallet->withdrawable_balance);
        $this->assertSame(1, CreatorWithdrawableLedger::where('wallet_id', $buyerWallet->id)->where('type', CreatorWithdrawableLedger::TYPE_REFUND_RESTORE)->count());
    }

    public function test_chapter_unlock_spending_and_refund_restore(): void
    {
        config(['vip.welcome_bonus_enabled' => false]);

        $admin = $this->createUser('admin');
        $creatorBuyer = $this->createUser('creator');
        $seller = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $ownComic = $this->createComic($creatorBuyer, 100); // earns 70 withdrawable
        $sellerComic = $this->createComic($seller, 100);
        $chapter = $this->createChapter($sellerComic, 25);

        $this->topUp($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $ownComic); // creatorBuyer: balance=70, withdrawable=70

        app(ChapterUnlockServiceInterface::class)->unlockChapter($creatorBuyer, $chapter);
        $wallet = Wallet::where('user_id', $creatorBuyer->id)->firstOrFail();
        $this->assertSame(45, (int) $wallet->balance);
        $this->assertSame(45, (int) $wallet->withdrawable_balance);

        $unlockTx = CoinTransaction::where('user_id', $creatorBuyer->id)->where('type', 'chapter_unlock')->firstOrFail();
        app(WalletServiceInterface::class)->refund($unlockTx->id, 'Chapter refund', null, $admin);

        $wallet->refresh();
        $this->assertSame(70, (int) $wallet->balance);
        $this->assertSame(70, (int) $wallet->withdrawable_balance);
        $this->assertWalletInvariant($wallet);
    }

    public function test_repurchase_after_refund_tracks_separate_transaction_and_restores_accurately(): void
    {
        config(['vip.welcome_bonus_enabled' => false]);

        $admin = $this->createUser('admin');
        $creatorBuyer = $this->createUser('creator');
        $seller = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $ownComic = $this->createComic($creatorBuyer, 100); // earns 70
        $sellerComic = $this->createComic($seller, 70);

        $this->topUp($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $ownComic); // balance=70, withdrawable=70

        // 1st purchase (withdrawable 70) -> refund -> restored 70
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creatorBuyer, $sellerComic);
        $purchase = ComicPurchase::where('user_id', $creatorBuyer->id)->where('comic_id', $sellerComic->id)->firstOrFail();
        $firstPurchaseTxId = (int) $purchase->transaction_id;

        app(ComicRefundServiceInterface::class)->refundPurchase($purchase->id, 'First refund', $admin, null, 'purchase_id');
        $wallet = Wallet::where('user_id', $creatorBuyer->id)->firstOrFail();
        $this->assertSame(70, (int) $wallet->balance);
        $this->assertSame(70, (int) $wallet->withdrawable_balance);

        // Top up 70 (non-withdrawable = 70, withdrawable = 70, total = 140)
        $this->topUp($creatorBuyer, 70);

        // Repurchase sellerComic for 70 -> Consumption Waterfall consumes 70 non-withdrawable first!
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creatorBuyer, $sellerComic);
        $purchase->refresh();
        $secondPurchaseTxId = (int) $purchase->transaction_id;
        $this->assertNotSame($firstPurchaseTxId, $secondPurchaseTxId);

        $wallet->refresh();
        $this->assertSame(70, (int) $wallet->balance);
        $this->assertSame(70, (int) $wallet->withdrawable_balance);

        // Refund the repurchase -> 2nd purchase was paid by topup (0 withdrawable_debit), so withdrawable MUST stay 70!
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase->id, 'Second refund', $admin, null, 'purchase_id');

        $wallet->refresh();
        $this->assertSame(140, (int) $wallet->balance);
        $this->assertSame(70, (int) $wallet->withdrawable_balance);
        $this->assertWalletInvariant($wallet);

        // Trying to refund the OLD 1st transaction_id must be rejected (422)
        $res = $this->actingAs($admin)->postJson('/api/admin/comic-purchases/refund', [
            'transaction_id' => $firstPurchaseTxId,
            'reason' => 'Old tx refund attempt',
        ]);
        $res->assertStatus(422);
    }

    public function test_refund_lookup_disambiguates_purchase_id_equal_to_another_purchases_transaction_id(): void
    {
        config(['vip.welcome_bonus_enabled' => false]);

        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $reader1 = $this->createUser('reader');
        $reader2 = $this->createUser('reader');

        $comic1 = $this->createComic($creator, 50);
        $comic2 = $this->createComic($creator, 60);

        $this->topUp($reader1, 100); // tx #1
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader1, $comic1); // purchase #1, reader tx #2, creator tx #3
        $purchase1 = ComicPurchase::where('user_id', $reader1->id)->firstOrFail();

        $this->topUp($reader2, 100); // tx #4
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader2, $comic2); // purchase #2, reader tx #5, creator tx #6
        $purchase2 = ComicPurchase::where('user_id', $reader2->id)->firstOrFail();

        // Confirm exact collision setup: purchase2->id === purchase1->transaction_id (both == 2)
        $this->assertSame((int) $purchase1->transaction_id, (int) $purchase2->id);

        // Refund purchase #2 via API /api/admin/comic-purchases/{id}/refund -> MUST refund purchase #2, NOT purchase #1!
        $res = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase2->id}/refund", [
            'reason' => 'Exact purchase id lookup test',
        ]);
        $res->assertStatus(200);

        $this->assertSame('active', $purchase1->fresh()->status);
        $this->assertSame('refunded', $purchase2->fresh()->status);

        // Also test refunding purchase #1 explicitly by transaction_id via /api/admin/comic-purchases/refund
        $resTx = $this->actingAs($admin)->postJson('/api/admin/comic-purchases/refund', [
            'transaction_id' => $purchase1->transaction_id,
            'reason' => 'Exact transaction id lookup test',
        ]);
        $resTx->assertStatus(200);
        $this->assertSame('refunded', $purchase1->fresh()->status);
    }

    public function test_idempotency_prevents_duplicate_withdrawable_credits_or_restores(): void
    {
        config(['vip.welcome_bonus_enabled' => false]);

        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $comic = $this->createComic($creator, 100);

        $this->topUp($reader, 100);

        $purchaseKey = 'idem-purchase-' . uniqid();
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comic, $purchaseKey, ['comic_id' => $comic->id]);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comic, $purchaseKey, ['comic_id' => $comic->id]);

        $creatorWallet = Wallet::where('user_id', $creator->id)->firstOrFail();
        $this->assertSame(70, (int) $creatorWallet->balance);
        $this->assertSame(70, (int) $creatorWallet->withdrawable_balance);
        $this->assertSame(1, CreatorWithdrawableLedger::where('wallet_id', $creatorWallet->id)->where('type', CreatorWithdrawableLedger::TYPE_EARNING_CREDIT)->count());

        $purchase = ComicPurchase::where('user_id', $reader->id)->where('comic_id', $comic->id)->firstOrFail();
        $refundKey = 'idem-refund-' . uniqid();
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase->id, 'Idempotent refund', $admin, $refundKey, 'purchase_id');
        app(ComicRefundServiceInterface::class)->refundPurchase($purchase->id, 'Idempotent refund', $admin, $refundKey, 'purchase_id');

        $creatorWallet->refresh();
        $this->assertSame(0, (int) $creatorWallet->balance);
        $this->assertSame(0, (int) $creatorWallet->withdrawable_balance);
        $this->assertSame(1, CreatorWithdrawableLedger::where('wallet_id', $creatorWallet->id)->where('type', CreatorWithdrawableLedger::TYPE_CLAWBACK_DEBIT)->count());
    }

    public function test_interlocking_concurrent_transactions_preserve_accounting_invariant(): void
    {
        config(['vip.welcome_bonus_enabled' => false]);

        $admin = $this->createUser('admin');
        $creatorA = $this->createUser('creator');
        $creatorB = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $comicA1 = $this->createComic($creatorA, 100); // earns 70
        $comicA2 = $this->createComic($creatorA, 100); // earns 70
        $comicB = $this->createComic($creatorB, 90);

        $this->topUp($reader, 500);
        $this->topUp($creatorA, 50); // non-withdrawable = 50

        // Reader buys comicA1 & comicA2 -> creatorA has 50 non-withdrawable + 140 withdrawable = 190
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comicA1);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $comicA2);

        // creatorA buys comicB (90 coins -> 50 non-withdrawable + 40 withdrawable) -> balance=100, withdrawable=100
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creatorA, $comicB);

        // Admin refunds reader on comicA1 (clawback 70 from creatorA -> balance=30, withdrawable=30)
        $pA1 = ComicPurchase::where('user_id', $reader->id)->where('comic_id', $comicA1->id)->firstOrFail();
        app(ComicRefundServiceInterface::class)->refundPurchase($pA1->id, 'Clawback A1', $admin, null, 'purchase_id');

        // Admin refunds creatorA on comicB (+90 coins; only 40 came from withdrawable -> balance=120, withdrawable=70)
        $pB = ComicPurchase::where('user_id', $creatorA->id)->where('comic_id', $comicB->id)->firstOrFail();
        app(ComicRefundServiceInterface::class)->refundPurchase($pB->id, 'Refund B', $admin, null, 'purchase_id');

        $walletA = Wallet::where('user_id', $creatorA->id)->firstOrFail();
        $this->assertSame(120, (int) $walletA->balance);
        $this->assertSame(70, (int) $walletA->withdrawable_balance);
        $this->assertWalletInvariant($walletA);

        $walletB = Wallet::where('user_id', $creatorB->id)->firstOrFail();
        $this->assertSame(0, (int) $walletB->balance);
        $this->assertSame(0, (int) $walletB->withdrawable_balance);
        $this->assertWalletInvariant($walletB);
    }

    public function test_admin_vip_refund_endpoint_routes_comic_purchase_through_comic_refund_service_without_double_restore(): void
    {
        config(['vip.welcome_bonus_enabled' => false]);

        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorBuyer = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $ownComic = $this->createComic($creatorBuyer, 100); // earns 70 withdrawable
        $targetComic = $this->createComic($creator, 70);

        $this->topUp($reader, 100);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($reader, $ownComic);
        app(ComicPurchaseServiceInterface::class)->purchaseComic($creatorBuyer, $targetComic);

        $purchase = ComicPurchase::where('user_id', $creatorBuyer->id)->where('comic_id', $targetComic->id)->firstOrFail();

        // Call legacy /api/admin/vip/refund with comic_purchase transaction_id
        $res = $this->actingAs($admin)->postJson('/api/admin/vip/refund', [
            'transaction_id' => $purchase->transaction_id,
            'reason' => 'VIP endpoint comic purchase refund',
        ]);
        $res->assertStatus(200);

        $buyerWallet = Wallet::where('user_id', $creatorBuyer->id)->firstOrFail();
        $creatorWallet = Wallet::where('user_id', $creator->id)->firstOrFail();

        // Buyer restored 70 withdrawable, creator clawed back 49 (70% of 70)
        $this->assertSame(70, (int) $buyerWallet->withdrawable_balance);
        $this->assertSame(0, (int) $creatorWallet->withdrawable_balance);
        $this->assertWalletInvariant($buyerWallet);
        $this->assertWalletInvariant($creatorWallet);

        // Must have exactly 1 refund CoinTransaction and 1 refund_restore ledger
        $this->assertSame(1, CoinTransaction::where('refund_for_transaction_id', $purchase->transaction_id)->count());
        $this->assertSame(1, CreatorWithdrawableLedger::where('wallet_id', $buyerWallet->id)->where('type', CreatorWithdrawableLedger::TYPE_REFUND_RESTORE)->count());

        // Retrying via /api/admin/comic-purchases/refund must fail 422 and NOT double-restore
        $this->actingAs($admin)->postJson('/api/admin/comic-purchases/refund', [
            'transaction_id' => $purchase->transaction_id,
            'reason' => 'Duplicate attempt across endpoints',
        ])->assertStatus(422);

        $this->assertWalletInvariant($buyerWallet);
        $this->assertSame(1, CreatorWithdrawableLedger::where('wallet_id', $buyerWallet->id)->where('type', CreatorWithdrawableLedger::TYPE_REFUND_RESTORE)->count());
    }
}
