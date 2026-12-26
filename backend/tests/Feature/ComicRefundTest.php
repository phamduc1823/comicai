<?php

namespace Tests\Feature;

use App\Events\NotificationCreated;
use App\Models\Chapter;
use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\ComicPurchase;
use App\Models\ComicRefund;
use App\Models\ComicRevenueDistribution;
use App\Models\CreatorDebtLedger;
use App\Models\PlatformRevenueLedger;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\CreatorRevenueClawbackNotification;
use App\Services\Contracts\ComicPurchaseServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ComicRefundTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['vip.revenue_share.creator_share_rate' => 7000]); // 70%
        config(['vip.revenue_share.denominator' => 10000]);
        config(['vip.comic_pricing.min_price' => 10]);
        config(['vip.comic_pricing.max_price' => 500]);
    }

    protected function createUser(string $role = 'reader', array $attributes = []): User
    {
        static $userCounter = 1;
        $userCounter++;
        $user = new User(array_merge([
            'name' => ucfirst($role) . " User {$userCounter}",
            'email' => "user_{$role}_{$userCounter}_" . time() . "_{$userCounter}@test.com",
            'password' => bcrypt('password123'),
        ], $attributes));
        $user->role = $role;
        $user->is_active = $attributes['is_active'] ?? true;
        $user->save();

        return $user;
    }

    protected function createComic(User $creator, array $attributes = []): Comic
    {
        static $comicCounter = 1;
        $comicCounter++;
        $comic = new Comic(array_merge([
            'user_id' => $creator->id,
            'title' => "Comic {$comicCounter}",
            'slug' => "comic-slug-{$comicCounter}-" . time() . "-{$comicCounter}",
            'cover_path' => "comics/covers/comic-{$comicCounter}.jpg",
            'author_name' => "Author {$comicCounter}",
            'is_vip' => true,
            'price' => 50,
            'status' => 'ongoing',
        ], $attributes));
        $comic->approval_status = $attributes['approval_status'] ?? 'approved';
        $comic->save();

        return $comic;
    }

    protected function createChapter(Comic $comic, array $attributes = []): Chapter
    {
        static $chapterCounter = 1;
        $chapterCounter++;

        return Chapter::create(array_merge([
            'comic_id' => $comic->id,
            'title' => "Chapter {$chapterCounter}",
            'slug' => "chapter-{$chapterCounter}-" . time() . "-{$chapterCounter}",
            'chapter_number' => $chapterCounter,
            'order' => $chapterCounter,
            'is_vip' => true,
            'status' => 'published',
            'approval_status' => 'approved',
        ], $attributes));
    }

    public function test_admin_can_successfully_refund_comic_purchase_when_creator_has_sufficient_balance(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        $readerWallet = Wallet::create(['user_id' => $reader->id, 'balance' => 200]);

        $comic = $this->createComic($creator, ['price' => 50]);
        $chapter = $this->createChapter($comic);

        // Reader purchases VIP comic
        $purchaseResponse = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase");
        $purchaseResponse->assertStatus(200);

        $purchase = ComicPurchase::where('user_id', $reader->id)->where('comic_id', $comic->id)->firstOrFail();
        $this->assertEquals('active', $purchase->status);
        $this->assertEquals(150, $readerWallet->fresh()->balance);
        $this->assertEquals(35, $creatorWallet->fresh()->balance);

        // Reader can access chapter
        $purchaseService = app(ComicPurchaseServiceInterface::class);
        $this->assertTrue($purchaseService->canAccessChapter($reader, $chapter));

        // Admin triggers refund
        $refundResponse = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Truyện vi phạm chính sách bản quyền',
        ]);

        $refundResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.gross_refund_amount', 50)
            ->assertJsonPath('data.creator_reversal_amount', 35)
            ->assertJsonPath('data.creator_clawback_amount', 35)
            ->assertJsonPath('data.creator_debt_created', 0)
            ->assertJsonPath('data.platform_reversal_amount', 15)
            ->assertJsonPath('data.status', 'completed');

        // Check balances
        $this->assertEquals(200, $readerWallet->fresh()->balance);
        $this->assertEquals(0, $creatorWallet->fresh()->balance);
        $this->assertEquals(0, $creatorWallet->fresh()->debt_balance);

        // Check purchase status and revocation
        $purchase->refresh();
        $this->assertEquals('refunded', $purchase->status);
        $this->assertNotNull($purchase->revoked_at);
        $this->assertNotNull($purchase->refund_transaction_id);

        // Check revenue distribution status
        $dist = ComicRevenueDistribution::where('purchase_id', $purchase->id)->firstOrFail();
        $this->assertEquals('refunded', $dist->status);

        // Check ComicRefund table
        $this->assertDatabaseHas('comic_refunds', [
            'purchase_id' => $purchase->id,
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'admin_id' => $admin->id,
            'gross_refund_amount' => 50,
            'creator_clawback_amount' => 35,
            'creator_debt_created' => 0,
            'platform_reversal_amount' => 15,
            'status' => 'completed',
        ]);

        $refund = ComicRefund::where('purchase_id', $purchase->id)->firstOrFail();

        // Check Platform Revenue Ledger entry
        $this->assertDatabaseHas('platform_revenue_ledgers', [
            'transaction_type' => 'platform_reversal',
            'amount' => 15,
            'purchase_id' => $purchase->id,
            'distribution_id' => $dist->id,
            'refund_id' => $refund->id,
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'admin_id' => $admin->id,
            'status' => 'completed',
        ]);

        // Check CoinTransactions
        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $reader->id,
            'type' => 'refund',
            'amount' => 50,
            'balance_after' => 200,
        ]);

        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $creator->id,
            'type' => 'creator_clawback',
            'amount' => 35,
            'balance_after' => 0,
        ]);

        // Reader access is strictly revoked
        $this->assertFalse($purchaseService->canAccessChapter($reader, $chapter));
    }

    public function test_partial_clawback_and_debt_creation_when_creator_has_insufficient_balance(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        $readerWallet = Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        // Reader purchases
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        // Creator spends 20 coins elsewhere, leaving only 15 coins
        $creatorWallet->fresh()->update(['balance' => 15]);

        // Admin refunds
        $response = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Tác giả yêu cầu gỡ truyện',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.creator_clawback_amount', 15)
            ->assertJsonPath('data.creator_debt_created', 20);

        // Creator wallet balance is 0 and debt_balance is 20
        $creatorWallet->refresh();
        $this->assertEquals(0, $creatorWallet->balance);
        $this->assertEquals(20, $creatorWallet->debt_balance);

        // Reader wallet fully refunded
        $this->assertEquals(100, $readerWallet->fresh()->balance);

        // Creator debt ledger entry created
        $this->assertDatabaseHas('creator_debt_ledgers', [
            'creator_id' => $creator->id,
            'type' => 'debt_incurred',
            'amount' => 20,
            'debt_before' => 0,
            'debt_after' => 20,
        ]);
    }

    public function test_zero_clawback_and_full_debt_creation_when_creator_has_zero_balance(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        $readerWallet = Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        // Creator withdrawn or spent all coins, balance = 0
        $creatorWallet->fresh()->update(['balance' => 0]);

        $response = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Hoàn tiền sự cố',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.creator_clawback_amount', 0)
            ->assertJsonPath('data.creator_debt_created', 35);

        $creatorWallet->refresh();
        $this->assertEquals(0, $creatorWallet->balance);
        $this->assertEquals(35, $creatorWallet->debt_balance);

        // Reader gets full 50 coins back
        $this->assertEquals(100, $readerWallet->fresh()->balance);

        // CreatorDebtLedger has 35 debt
        $this->assertDatabaseHas('creator_debt_ledgers', [
            'creator_id' => $creator->id,
            'type' => 'debt_incurred',
            'amount' => 35,
            'debt_before' => 0,
            'debt_after' => 35,
        ]);
    }

    public function test_creator_is_notified_when_refund_creates_debt(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);
        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);
        $comic = $this->createComic($creator, ['price' => 100]);

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $creatorWallet->refresh()->update(['balance' => 0, 'withdrawable_balance' => 0]);
        $purchase = ComicPurchase::where('user_id', $reader->id)->where('comic_id', $comic->id)->firstOrFail();

        $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Truyện bị khiếu nại',
        ])->assertStatus(200)->assertJsonPath('data.creator_debt_created', 70);

        $notifications = $creator->notifications()->where('type', CreatorRevenueClawbackNotification::class)->get();
        $this->assertCount(1, $notifications);
        $this->assertSame(70, $notifications->first()->data['debt_created']);
        $this->assertStringContainsString('ghi nhận 70 Coin nợ', $notifications->first()->data['body']);
    }

    /** The browser refreshes the wallet from these types, so each one must reach it as its kind. */
    public function test_sale_and_refund_reach_the_creator_and_reader_in_realtime_with_their_kind(): void
    {
        Event::fake([NotificationCreated::class]);
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);
        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);
        $comic = $this->createComic($creator, ['price' => 100]);

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->where('comic_id', $comic->id)->firstOrFail();
        $this->actingAs($this->createUser('admin'))->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Truyện bị khiếu nại',
        ])->assertStatus(200);

        $types = fn (User $user) => Event::dispatched(NotificationCreated::class, fn ($e) => $e->recipientId === $user->id)
            ->map(fn ($args) => $args[0]->notificationPayload['type'])->values()->all();
        $this->assertEqualsCanonicalizing(['creator_revenue_received', 'creator_revenue_clawback'], $types($creator));
        $this->assertContains('wallet_refund', $types($reader));
    }

    public function test_debt_accumulation_when_creator_already_has_debt(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0, 'debt_balance' => 15]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        // Drain creator balance to 0 again
        $creatorWallet->fresh()->update(['balance' => 0, 'debt_balance' => 15]);

        $response = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Hoàn tiền tích lũy nợ',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.creator_debt_created', 35);

        $creatorWallet->refresh();
        $this->assertEquals(50, $creatorWallet->debt_balance); // 15 + 35

        $this->assertDatabaseHas('creator_debt_ledgers', [
            'creator_id' => $creator->id,
            'type' => 'debt_incurred',
            'amount' => 35,
            'debt_before' => 15,
            'debt_after' => 50,
        ]);
    }

    public function test_future_comic_purchase_revenue_recovers_creator_debt_when_revenue_greater_than_debt(): void
    {
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0, 'debt_balance' => 20]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]); // Creator gets 35 coins

        // Reader purchases comic
        $response = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase");
        $response->assertStatus(200);

        // Debt was 20, revenue is 35 -> 20 recovered, debt cleared to 0, 15 credited to wallet
        $creatorWallet->refresh();
        $this->assertEquals(0, $creatorWallet->debt_balance);
        $this->assertEquals(15, $creatorWallet->balance);

        $this->assertDatabaseHas('creator_debt_ledgers', [
            'creator_id' => $creator->id,
            'type' => 'debt_recovered',
            'amount' => 20,
            'debt_before' => 20,
            'debt_after' => 0,
        ]);

        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $creator->id,
            'type' => 'creator_revenue',
            'amount' => 15,
            'balance_after' => 15,
        ]);
    }

    public function test_future_comic_purchase_revenue_recovers_creator_debt_when_revenue_equals_debt(): void
    {
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0, 'debt_balance' => 35]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]); // Creator gets 35

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);

        // Debt 35 fully recovered, wallet balance stays 0
        $creatorWallet->refresh();
        $this->assertEquals(0, $creatorWallet->debt_balance);
        $this->assertEquals(0, $creatorWallet->balance);

        $this->assertDatabaseHas('creator_debt_ledgers', [
            'creator_id' => $creator->id,
            'type' => 'debt_recovered',
            'amount' => 35,
            'debt_before' => 35,
            'debt_after' => 0,
        ]);

        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $creator->id,
            'type' => 'creator_revenue',
            'amount' => 0,
            'balance_after' => 0,
        ]);
    }

    public function test_future_comic_purchase_revenue_recovers_creator_debt_when_revenue_less_than_debt(): void
    {
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0, 'debt_balance' => 50]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]); // Creator gets 35

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);

        // Debt was 50, recovered 35 -> debt is now 15, wallet balance stays 0
        $creatorWallet->refresh();
        $this->assertEquals(15, $creatorWallet->debt_balance);
        $this->assertEquals(0, $creatorWallet->balance);

        $this->assertDatabaseHas('creator_debt_ledgers', [
            'creator_id' => $creator->id,
            'type' => 'debt_recovered',
            'amount' => 35,
            'debt_before' => 50,
            'debt_after' => 15,
        ]);
    }

    public function test_idempotency_prevents_duplicate_refunds(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 100]);

        $reader = $this->createUser('reader');
        $readerWallet = Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        $key = 'idemp_refund_test_' . time();

        // 1st request
        $res1 = $this->actingAs($admin)->withHeaders(['X-Idempotency-Key' => $key])
            ->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
                'reason' => 'Lý do hoàn tiền',
            ]);

        $res1->assertStatus(200)
            ->assertJsonPath('data.is_idempotent_replay', false);

        $this->assertEquals(100, $readerWallet->fresh()->balance);

        // 2nd request with exact same idempotency key
        $res2 = $this->actingAs($admin)->withHeaders(['X-Idempotency-Key' => $key])
            ->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
                'reason' => 'Lý do hoàn tiền',
            ]);

        $res2->assertStatus(200)
            ->assertJsonPath('data.is_idempotent_replay', true);

        // Reader balance still 100, no double credit
        $this->assertEquals(100, $readerWallet->fresh()->balance);

        // Only 1 ComicRefund and 1 refund transaction exist
        $this->assertEquals(1, ComicRefund::where('purchase_id', $purchase->id)->count());
        $this->assertEquals(1, CoinTransaction::where('user_id', $reader->id)->where('type', 'refund')->count());
    }

    public function test_cannot_refund_already_refunded_purchase_without_idempotency(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 100]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        // First refund succeeds
        $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Lý do 1',
        ])->assertStatus(200);

        // Second refund fails
        $res = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Lý do 2',
        ]);

        $res->assertStatus(422);
    }

    public function test_non_admin_cannot_trigger_refund(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $comic = $this->createComic($creator, ['price' => 50]);

        $purchase = ComicPurchase::create([
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
            'status' => 'active',
            'price_paid' => 50,
            'purchase_count' => 1,
            'purchased_at' => now(),
        ]);

        // Reader attempt
        $this->actingAs($reader)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Hacker attempt',
        ])->assertStatus(403);

        // Creator attempt
        $this->actingAs($creator)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Hacker attempt',
        ])->assertStatus(403);
    }

    public function test_refund_fails_when_reason_is_empty(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $comic = $this->createComic($creator, ['price' => 50]);

        $purchase = ComicPurchase::create([
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
            'status' => 'active',
            'price_paid' => 50,
            'purchase_count' => 1,
            'purchased_at' => now(),
        ]);

        $res = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => '',
        ]);

        $res->assertStatus(422);
    }

    public function test_cannot_refund_non_existent_purchase(): void
    {
        $admin = $this->createUser('admin');

        $res = $this->actingAs($admin)->postJson('/api/admin/comic-purchases/9999999/refund', [
            'reason' => 'Not found test',
        ]);

        $res->assertStatus(404);
    }

    public function test_platform_share_reversal_is_accurately_recorded_in_platform_revenue_ledgers(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        // Price 70 Coins: creator rate 70% -> creator 49, platform 21
        $comic = $this->createComic($creator, ['price' => 70]);

        $purchaseRes = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase");
        $purchaseRes->assertStatus(200);

        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();
        $distribution = ComicRevenueDistribution::where('purchase_id', $purchase->id)->firstOrFail();

        $this->assertEquals(70, $distribution->gross_amount);
        $this->assertEquals(49, $distribution->creator_amount);
        $this->assertEquals(21, $distribution->platform_amount);
        $this->assertEquals(70, $distribution->creator_amount + $distribution->platform_amount);

        // Refund request
        $refundRes = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Platform reversal test',
        ]);
        $refundRes->assertStatus(200);

        $refund = ComicRefund::where('purchase_id', $purchase->id)->firstOrFail();
        $this->assertEquals(21, $refund->platform_reversal_amount);

        // Verify Platform Revenue Ledger
        $platformLedgers = PlatformRevenueLedger::where('purchase_id', $purchase->id)->get();
        $this->assertCount(1, $platformLedgers);

        $ledger = $platformLedgers->first();
        $this->assertEquals('platform_reversal', $ledger->transaction_type);
        $this->assertEquals(21, $ledger->amount);
        $this->assertEquals($distribution->id, $ledger->distribution_id);
        $this->assertEquals($refund->id, $ledger->refund_id);
        $this->assertEquals($comic->id, $ledger->comic_id);
        $this->assertEquals($reader->id, $ledger->reader_id);
        $this->assertEquals($creator->id, $ledger->creator_id);
        $this->assertEquals($admin->id, $ledger->admin_id);
        $this->assertEquals('completed', $ledger->status);

        // Verify Relations
        $this->assertTrue($refund->platformRevenueLedger->is($ledger));
        $this->assertTrue($purchase->platformRevenueLedgers->contains($ledger));
        $this->assertTrue($distribution->platformRevenueLedgers->contains($ledger));
    }

    public function test_platform_share_reversal_is_idempotent_and_does_not_duplicate(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        $key = 'plat_reversal_idemp_' . time();

        // 1st refund call
        $res1 = $this->actingAs($admin)->withHeaders(['X-Idempotency-Key' => $key])
            ->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
                'reason' => 'Idempotency test',
            ]);
        $res1->assertStatus(200);

        // 2nd refund call with exact same idempotency key
        $res2 = $this->actingAs($admin)->withHeaders(['X-Idempotency-Key' => $key])
            ->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
                'reason' => 'Idempotency test',
            ]);
        $res2->assertStatus(200)
            ->assertJsonPath('data.is_idempotent_replay', true);

        // Verify only 1 PlatformRevenueLedger exists
        $this->assertEquals(1, PlatformRevenueLedger::where('purchase_id', $purchase->id)->count());
        $this->assertEquals(1, ComicRefund::where('purchase_id', $purchase->id)->count());
    }

    public function test_platform_share_reversal_ledger_is_immutable(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Immutability test',
        ])->assertStatus(200);

        $ledger = PlatformRevenueLedger::where('purchase_id', $purchase->id)->firstOrFail();

        // Attempting to update throws LogicException
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('append-only');
        $ledger->amount = 999;
        $ledger->save();
    }

    /**
     * Test A — Creator wallet has insufficient coins (e.g., creator already spent coins).
     * Gross: 50, Creator share: 35, Platform share: 15. Creator wallet: 10.
     * Platform reversal must strictly remain 15, NOT (50 - 10) = 40!
     */
    public function test_test_a_creator_wallet_insufficient_coins_preserves_platform_share(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        $readerWallet = Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        // Purchase: Reader pays 50, Creator gets 35, Platform gets 15
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        // Creator manually spends/withdraws coins down to 10
        $creatorWallet->refresh();
        $this->assertEquals(35, $creatorWallet->balance);
        $creatorWallet->balance = 10;
        $creatorWallet->save();

        // Admin triggers refund
        $res = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Test A: Creator spent coins',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.gross_refund_amount', 50)
            ->assertJsonPath('data.creator_reversal_amount', 35)
            ->assertJsonPath('data.creator_clawback_amount', 10)
            ->assertJsonPath('data.creator_debt_created', 25)
            ->assertJsonPath('data.platform_reversal_amount', 15);

        // Reader gets full 50 back (balance was 50 + 50 = 100)
        $this->assertEquals(100, $readerWallet->fresh()->balance);

        // Creator wallet balance down to 0, debt balance is 25
        $this->assertEquals(0, $creatorWallet->fresh()->balance);
        $this->assertEquals(25, $creatorWallet->fresh()->debt_balance);

        // Platform reversal ledger entry must strictly be 15
        $ledger = PlatformRevenueLedger::where('purchase_id', $purchase->id)->firstOrFail();
        $this->assertEquals(15, $ledger->amount);
        $this->assertEquals('platform_reversal', $ledger->transaction_type);

        // Total allocation check: Creator original share + Platform share == Gross purchase
        $refund = ComicRefund::where('purchase_id', $purchase->id)->firstOrFail();
        $this->assertEquals(50, $refund->creator_reversal_amount + $refund->platform_reversal_amount);
    }

    /**
     * Test B — Creator wallet has exactly 0 coins (full clawback shortfall).
     * Gross: 50, Creator share: 35, Platform share: 15. Creator wallet: 0.
     * Platform reversal must strictly remain 15, NOT 50!
     */
    public function test_test_b_creator_wallet_zero_balance_preserves_platform_share(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        // Creator drains entire wallet to 0
        $creatorWallet = $creatorWallet->fresh();
        $creatorWallet->balance = 0;
        $creatorWallet->save();

        // Admin triggers refund
        $res = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Test B: Zero balance clawback',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.gross_refund_amount', 50)
            ->assertJsonPath('data.creator_reversal_amount', 35)
            ->assertJsonPath('data.creator_clawback_amount', 0)
            ->assertJsonPath('data.creator_debt_created', 35)
            ->assertJsonPath('data.platform_reversal_amount', 15);

        // Platform reversal ledger entry must be 15, never 50
        $ledger = PlatformRevenueLedger::where('purchase_id', $purchase->id)->firstOrFail();
        $this->assertEquals(15, $ledger->amount);
        $this->assertNotEquals(50, $ledger->amount);

        $this->assertEquals(35, $creatorWallet->fresh()->debt_balance);
    }

    /**
     * Test C — Distribution record is missing (Fallback calculation).
     * Uses historical creator_revenue transaction and debt ledger snapshot to determine exact shares.
     * Must not derive platform share from creator's current wallet balance.
     */
    public function test_test_c_missing_distribution_fallback_calculates_correct_shares(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        $readerWallet = Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        // Simulate legacy data where ComicRevenueDistribution record was deleted or not created
        ComicRevenueDistribution::where('purchase_id', $purchase->id)->delete();

        // Change comic price to 200 to verify refund does NOT use current VIP price
        $comic->price = 200;
        $comic->save();

        // Creator balance drained to 5
        $creatorWallet->balance = 5;
        $creatorWallet->save();

        // Trigger refund
        $res = $this->actingAs($admin)->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
            'reason' => 'Test C: Missing distribution fallback',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.gross_refund_amount', 50)
            ->assertJsonPath('data.creator_reversal_amount', 35)
            ->assertJsonPath('data.creator_clawback_amount', 5)
            ->assertJsonPath('data.creator_debt_created', 30)
            ->assertJsonPath('data.platform_reversal_amount', 15);

        // Reader refunded exact price paid (50), NOT current comic price (200)
        $this->assertEquals(100, $readerWallet->fresh()->balance);

        // Platform ledger accurately records 15
        $ledger = PlatformRevenueLedger::where('purchase_id', $purchase->id)->firstOrFail();
        $this->assertEquals(15, $ledger->amount);
    }

    /**
     * Test D — Concurrent idempotency verification with ledger counts.
     */
    public function test_test_d_idempotency_prevents_duplicate_platform_reversal_and_debt(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        $readerWallet = Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $purchase = ComicPurchase::where('user_id', $reader->id)->firstOrFail();

        $key = 'test_d_idemp_' . time();

        // Request 1
        $res1 = $this->actingAs($admin)->withHeaders(['X-Idempotency-Key' => $key])
            ->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
                'reason' => 'Test D',
            ]);
        $res1->assertStatus(200)->assertJsonPath('data.is_idempotent_replay', false);

        // Request 2 (Retry)
        $res2 = $this->actingAs($admin)->withHeaders(['X-Idempotency-Key' => $key])
            ->postJson("/api/admin/comic-purchases/{$purchase->id}/refund", [
                'reason' => 'Test D',
            ]);
        $res2->assertStatus(200)->assertJsonPath('data.is_idempotent_replay', true);

        // Assert strictly 1 ComicRefund, 1 PlatformRevenueLedger, and 1 reader refund transaction
        $this->assertEquals(1, ComicRefund::where('purchase_id', $purchase->id)->count());
        $this->assertEquals(1, PlatformRevenueLedger::where('purchase_id', $purchase->id)->count());
        $this->assertEquals(1, CoinTransaction::where('user_id', $reader->id)->where('type', 'refund')->count());
        $this->assertEquals(1, CoinTransaction::where('user_id', $creator->id)->where('type', 'creator_clawback')->count());

        // Balance not double credited
        $this->assertEquals(100, $readerWallet->fresh()->balance);
    }
}
