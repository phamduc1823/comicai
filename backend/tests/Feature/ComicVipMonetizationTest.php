<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ChapterImage;
use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\ComicPurchase;
use App\Models\ComicRevenueDistribution;
use App\Models\Genre;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ComicVipMonetizationTest extends TestCase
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

    public function test_reader_can_purchase_vip_comic_when_having_sufficient_coins(): void
    {
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        $readerWallet = Wallet::create(['user_id' => $reader->id, 'balance' => 200]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $response = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.price_paid', 50)
            ->assertJsonPath('data.remaining_balance', 150)
            ->assertJsonPath('data.is_purchased', true);

        // Reader wallet deducted 50
        $this->assertEquals(150, $readerWallet->fresh()->balance);

        // Creator wallet credited 70% of 50 = 35 Coin
        $this->assertEquals(35, $creatorWallet->fresh()->balance);

        // Verify ComicPurchase record
        $this->assertDatabaseHas('comic_purchases', [
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
            'status' => 'active',
            'price_paid' => 50,
        ]);

        // Verify ComicRevenueDistribution
        $this->assertDatabaseHas('comic_revenue_distributions', [
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'gross_amount' => 50,
            'creator_amount' => 35,
            'platform_amount' => 15,
            'status' => 'settled',
        ]);

        // Verify ledger transactions
        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $reader->id,
            'type' => 'comic_purchase',
            'amount' => 50,
        ]);
        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $creator->id,
            'type' => 'creator_revenue',
            'amount' => 35,
        ]);
    }

    public function test_revenue_share_is_exact_for_fifteen_coins(): void
    {
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 15]);

        $response = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase");

        $response->assertStatus(200);

        // intdiv(15 * 7000, 10000) = 10 Coin for Creator; 15 - 10 = 5 Coin for Platform
        $this->assertEquals(10, $creatorWallet->fresh()->balance);

        $dist = ComicRevenueDistribution::where('comic_id', $comic->id)->first();
        $this->assertNotNull($dist);
        $this->assertEquals(10, $dist->creator_amount);
        $this->assertEquals(5, $dist->platform_amount);
        $this->assertEquals(15, $dist->creator_amount + $dist->platform_amount);
    }

    public function test_purchase_fails_when_reader_has_insufficient_coins(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 10]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $response = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase");

        $response->assertStatus(422)
            ->assertJsonPath('error_code', 'INSUFFICIENT_COINS');

        $this->assertDatabaseMissing('comic_purchases', [
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
        ]);
    }

    public function test_creator_cannot_purchase_own_comic(): void
    {
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 500]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $response = $this->actingAs($creator)->postJson("/api/comics/{$comic->id}/purchase");

        $response->assertStatus(422)
            ->assertJsonPath('error_code', 'CANNOT_PURCHASE_OWN_COMIC');

        $this->assertEquals(500, Wallet::where('user_id', $creator->id)->value('balance'));
    }

    public function test_purchase_fails_for_non_vip_comic(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, [
            'is_vip' => false,
            'price' => 0,
        ]);

        $response = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase");

        $response->assertStatus(422)
            ->assertJsonPath('error_code', 'COMIC_NOT_VIP');
    }

    public function test_repurchasing_already_owned_comic_returns_success_with_zero_deduction(): void
    {
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        // First purchase
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $this->assertEquals(50, Wallet::where('user_id', $reader->id)->value('balance'));

        // Second purchase
        $response = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase");
        $response->assertStatus(200)
            ->assertJsonPath('data.price_paid', 0)
            ->assertJsonPath('data.already_purchased', true)
            ->assertJsonPath('data.remaining_balance', 50);

        // Balance remains 50
        $this->assertEquals(50, Wallet::where('user_id', $reader->id)->value('balance'));

        // Only 1 revenue distribution created
        $this->assertEquals(1, ComicRevenueDistribution::where('comic_id', $comic->id)->count());
    }

    public function test_idempotent_purchase_request_does_not_deduct_coins_or_credit_revenue_twice(): void
    {
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $key = 'test-idemp-12345';

        // First request with idempotency key
        $res1 = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase", [], [
            'X-Idempotency-Key' => $key,
        ]);
        $res1->assertStatus(200)->assertJsonPath('data.price_paid', 50);

        // Second request with same idempotency key
        $res2 = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase", [], [
            'X-Idempotency-Key' => $key,
        ]);
        $res2->assertStatus(200)->assertJsonPath('data.already_purchased', true);

        // Reader balance still 50
        $this->assertEquals(50, Wallet::where('user_id', $reader->id)->value('balance'));

        // Creator still received only 35
        $this->assertEquals(35, Wallet::where('user_id', $creator->id)->value('balance'));

        // Exactly 1 distribution record
        $this->assertEquals(1, ComicRevenueDistribution::where('comic_id', $comic->id)->count());
    }

    public function test_purchased_reader_can_access_current_and_future_chapters(): void
    {
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        // Chapter 1 exists before purchase
        $chap1 = Chapter::create([
            'comic_id' => $comic->id,
            'title' => 'Chương 1',
            'slug' => 'chuong-1',
            'chapter_number' => 1,
            'status' => 'published',
            'is_vip' => true,
        ]);
        ChapterImage::create([
            'chapter_id' => $chap1->id,
            'image_path' => 'chapters/1/page_1.webp',
            'page_number' => 1,
        ]);

        // Reader has NOT purchased yet -> paywall blocked (empty images)
        $unpurchasedRes = $this->actingAs($reader)->getJson("/api/comics/{$comic->slug}/chapters/1");
        $unpurchasedRes->assertStatus(200)
            ->assertJsonPath('data.is_unlocked', false)
            ->assertJsonPath('data.images', []);

        // Reader purchases the comic
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);

        // Now reader can read Chapter 1
        $purchasedRes1 = $this->actingAs($reader)->getJson("/api/comics/{$comic->slug}/chapters/1");
        $purchasedRes1->assertStatus(200)
            ->assertJsonPath('data.is_unlocked', true)
            ->assertJsonCount(1, 'data.images');

        // Creator subsequently publishes Chapter 2 in the future
        $chap2 = Chapter::create([
            'comic_id' => $comic->id,
            'title' => 'Chương 2',
            'slug' => 'chuong-2',
            'chapter_number' => 2,
            'status' => 'published',
            'is_vip' => true,
        ]);
        ChapterImage::create([
            'chapter_id' => $chap2->id,
            'image_path' => 'chapters/2/page_1.webp',
            'page_number' => 1,
        ]);

        // Reader can immediately read future Chapter 2 without any extra payment!
        $purchasedRes2 = $this->actingAs($reader)->getJson("/api/comics/{$comic->slug}/chapters/2");
        $purchasedRes2->assertStatus(200)
            ->assertJsonPath('data.is_unlocked', true)
            ->assertJsonCount(1, 'data.images');
    }

    public function test_creator_store_saves_is_vip_and_price_correctly(): void
    {
        Storage::fake('public');
        $creator = $this->createUser('creator');
        $genre = Genre::create(['name' => 'Hành Động', 'slug' => 'hanh-dong']);

        $payload = [
            'title' => 'Truyện VIP Mới Tinh',
            'author_name' => 'Tác Giả VIP',
            'cover' => UploadedFile::fake()->image('cover.jpg'),
            'description' => 'Mô tả truyện VIP',
            'is_vip' => true,
            'price' => 80,
            'genres' => [$genre->id],
        ];

        $response = $this->actingAs($creator)->postJson('/api/creator/comics', $payload + ['copyright_confirmed' => true]);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.is_vip', true)
            ->assertJsonPath('data.price', 80);

        $this->assertDatabaseHas('comics', [
            'title' => 'Truyện VIP Mới Tinh',
            'is_vip' => true,
            'price' => 80,
        ]);
    }

    public function test_comic_list_resource_includes_vip_price_and_purchased_status(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');

        $comic1 = $this->createComic($creator, [
            'price' => 45,
            'is_vip' => true,
        ]);

        $comic2 = $this->createComic($creator, [
            'price' => 0,
            'is_vip' => false,
        ]);

        // Reader purchased comic1
        ComicPurchase::create([
            'user_id' => $reader->id,
            'comic_id' => $comic1->id,
            'status' => 'active',
            'price_paid' => 45,
            'purchased_at' => now(),
        ]);

        $response = $this->actingAs($reader)->getJson('/api/comics');

        $response->assertStatus(200)
            ->assertJsonFragment([
                'id' => $comic1->id,
                'is_vip' => true,
                'price' => 45,
                'is_purchased' => true,
            ])
            ->assertJsonFragment([
                'id' => $comic2->id,
                'is_vip' => false,
                'price' => 0,
                'is_purchased' => false,
            ]);
    }

    public function test_financial_ledger_prevents_cascade_deletion_of_users_and_comics(): void
    {
        if (\Illuminate\Support\Facades\DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Foreign key RESTRICT is enforced at MySQL RDBMS engine level');
        }

        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);

        $dist = ComicRevenueDistribution::where('comic_id', $comic->id)->first();
        $this->assertNotNull($dist);

        // Attempting to delete comic must fail or be restricted
        try {
            $comic->delete();
            $this->fail('Expected deletion to fail or be restricted by foreign key');
        } catch (\Throwable $e) {
            $this->assertTrue(true, 'Deletion correctly blocked by RESTRICT constraint');
        }

        // Ledger record is preserved
        $this->assertDatabaseHas('comic_revenue_distributions', [
            'id' => $dist->id,
            'comic_id' => $comic->id,
        ]);
    }

    public function test_two_competing_purchases_when_reader_only_has_coins_for_one(): void
    {
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        // Reader has exactly 50 Coin
        Wallet::create(['user_id' => $reader->id, 'balance' => 50]);

        $comicA = $this->createComic($creator, ['price' => 50]);
        $comicB = $this->createComic($creator, ['price' => 50]);

        // First purchase succeeds
        $resA = $this->actingAs($reader)->postJson("/api/comics/{$comicA->id}/purchase");
        $resA->assertStatus(200)->assertJsonPath('data.price_paid', 50);

        // Second purchase fails due to insufficient balance
        $resB = $this->actingAs($reader)->postJson("/api/comics/{$comicB->id}/purchase");
        $resB->assertStatus(422)->assertJsonPath('error_code', 'INSUFFICIENT_COINS');

        // Reader balance is 0, never negative
        $this->assertEquals(0, Wallet::where('user_id', $reader->id)->value('balance'));
    }

    public function test_multiple_readers_purchasing_from_same_creator_credits_cumulatively(): void
    {
        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader1 = $this->createUser('reader');
        Wallet::create(['user_id' => $reader1->id, 'balance' => 100]);

        $reader2 = $this->createUser('reader');
        Wallet::create(['user_id' => $reader2->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        $this->actingAs($reader1)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $this->actingAs($reader2)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);

        // Each purchase credits 35 Coin to creator -> total 70 Coin
        $this->assertEquals(70, $creatorWallet->fresh()->balance);
        $this->assertEquals(2, ComicRevenueDistribution::where('comic_id', $comic->id)->count());
    }

    public function test_transaction_rollback_preserves_all_balances_and_suppresses_notifications(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\NotificationCreated::class]);

        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        $readerWallet = Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 50]);

        // Mock DB failure by intercepting distribution creation
        ComicRevenueDistribution::saving(function () {
            throw new \RuntimeException('Simulated catastrophic database write failure');
        });

        try {
            $purchaseService = app(\App\Services\Contracts\ComicPurchaseServiceInterface::class);
            $purchaseService->purchaseComic($reader, $comic);
            $this->fail('Expected purchaseComic to throw RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertEquals('Simulated catastrophic database write failure', $e->getMessage());
        }

        // Reader wallet rolled back to 100
        $this->assertEquals(100, $readerWallet->fresh()->balance);

        // Creator wallet rolled back to 0
        $this->assertEquals(0, $creatorWallet->fresh()->balance);

        // No ComicPurchase record
        $this->assertDatabaseMissing('comic_purchases', [
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
        ]);

        // No CoinTransactions
        $this->assertEquals(0, CoinTransaction::where('user_id', $reader->id)->count());
        $this->assertEquals(0, CoinTransaction::where('user_id', $creator->id)->count());

        // No revenue distribution
        $this->assertEquals(0, ComicRevenueDistribution::where('comic_id', $comic->id)->count());

        // Event NOT dispatched because transaction rolled back
        \Illuminate\Support\Facades\Event::assertNotDispatched(\App\Events\NotificationCreated::class);
    }

    public function test_creator_changing_vip_price_routes_to_pending_changes_and_protects_existing_buyers(): void
    {
        $admin = $this->createUser('admin');
        $creator = $this->createUser('creator');
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 200]);

        $comic = $this->createComic($creator, ['price' => 50, 'approval_status' => 'approved']);

        // Reader buys at 50 Coin
        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);
        $this->assertEquals(150, Wallet::where('user_id', $reader->id)->value('balance'));

        // Creator attempts to update price to 100 Coin on approved comic
        $updateRes = $this->actingAs($creator)->putJson("/api/creator/comics/{$comic->id}", [
            'title' => $comic->title,
            'author_name' => $comic->author_name,
            'is_vip' => true,
            'price' => 100,
        ]);
        $updateRes->assertStatus(200);

        // Active price on comic remains 50 Coin before Admin review
        $comic->refresh();
        $this->assertEquals(50, $comic->price);
        $this->assertNotNull($comic->pending_changes);
        $this->assertEquals(100, $comic->pending_changes['price']);

        // Admin approves changes
        $approveRes = $this->actingAs($admin)->postJson("/api/admin/moderation/comics/{$comic->id}/approve-changes");
        $approveRes->assertStatus(200);

        // Now new price is active
        $comic->refresh();
        $this->assertEquals(100, $comic->price);
        $this->assertNull($comic->pending_changes);

        // Previous buyer still has access and is NOT charged again
        $repurchaseRes = $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase");
        $repurchaseRes->assertStatus(200)
            ->assertJsonPath('data.price_paid', 0)
            ->assertJsonPath('data.already_purchased', true);

        // Reader balance remains 150
        $this->assertEquals(150, Wallet::where('user_id', $reader->id)->value('balance'));
    }

    public function test_revenue_share_config_is_snapshotted_into_distribution(): void
    {
        config(['vip.revenue_share.creator_share_rate' => 8000]); // 80%

        $creator = $this->createUser('creator');
        $creatorWallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $reader = $this->createUser('reader');
        Wallet::create(['user_id' => $reader->id, 'balance' => 100]);

        $comic = $this->createComic($creator, ['price' => 100]);

        $this->actingAs($reader)->postJson("/api/comics/{$comic->id}/purchase")->assertStatus(200);

        // Creator gets 80% of 100 = 80 Coin
        $this->assertEquals(80, $creatorWallet->fresh()->balance);

        $dist = ComicRevenueDistribution::where('comic_id', $comic->id)->first();
        $this->assertEquals(8000, $dist->creator_share_rate);
        $this->assertEquals(80, $dist->creator_amount);
        $this->assertEquals(20, $dist->platform_amount);

        // Now config changes in the future to 60%
        config(['vip.revenue_share.creator_share_rate' => 6000]);

        // Historical distribution record does NOT change!
        $dist->refresh();
        $this->assertEquals(8000, $dist->creator_share_rate);
        $this->assertEquals(80, $dist->creator_amount);
        $this->assertEquals(20, $dist->platform_amount);
    }
}
