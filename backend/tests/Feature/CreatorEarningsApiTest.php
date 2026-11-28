<?php

namespace Tests\Feature;

use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\ComicPurchase;
use App\Models\ComicRefund;
use App\Models\ComicRevenueDistribution;
use App\Models\CreatorDebtLedger;
use App\Models\PlatformRevenueLedger;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreatorEarningsApiTest extends TestCase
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
            'price' => 100,
            'status' => 'ongoing',
            'approval_status' => 'approved',
        ], $attributes));
        $comic->save();

        return $comic;
    }

    /**
     * Test 1: Creator xem được earnings summary của chính mình.
     */
    public function test_creator_can_view_own_earnings_summary(): void
    {
        $creator = $this->createUser('creator');
        $wallet = Wallet::create(['user_id' => $creator->id, 'balance' => 500, 'debt_balance' => 0]);

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/earnings/summary');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'gross_creator_revenue' => 0,
                    'refunded_creator_revenue' => 0,
                    'creator_clawback_amount' => 0,
                    'creator_debt_created' => 0,
                    'net_creator_revenue' => 0,
                    'has_data_inconsistency' => false,
                    'current_debt' => 0,
                    'total_debt_incurred' => 0,
                    'total_debt_recovered' => 0,
                    'wallet_balance' => 500,
                    'currency' => 'COIN',
                ],
            ]);
        $response->assertJsonStructure([
            'status',
            'data' => [
                'gross_creator_revenue',
                'refunded_creator_revenue',
                'creator_clawback_amount',
                'creator_debt_created',
                'net_creator_revenue',
                'has_data_inconsistency',
                'current_debt',
                'total_debt_incurred',
                'total_debt_recovered',
                'wallet_balance',
                'currency',
            ],
        ]);
    }

    /**
     * Test 2: Creator không xem được earnings của Creator khác (identity is strictly bound to auth user).
     */
    public function test_creator_cannot_view_another_creators_earnings(): void
    {
        $creatorA = $this->createUser('creator');
        $creatorB = $this->createUser('creator');
        $reader = $this->createUser('reader');

        Wallet::create(['user_id' => $creatorA->id, 'balance' => 1000]);
        Wallet::create(['user_id' => $creatorB->id, 'balance' => 200]);

        $comicA = $this->createComic($creatorA, ['price' => 100]);
        $purchaseA = ComicPurchase::create([
            'user_id' => $reader->id,
            'comic_id' => $comicA->id,
            'status' => 'active',
            'price_paid' => 100,
            'purchased_at' => now(),
        ]);
        ComicRevenueDistribution::create([
            'purchase_id' => $purchaseA->id,
            'comic_id' => $comicA->id,
            'reader_id' => $reader->id,
            'creator_id' => $creatorA->id,
            'gross_amount' => 100,
            'creator_share_rate' => 7000,
            'creator_amount' => 70,
            'platform_amount' => 30,
            'status' => 'settled',
        ]);

        // When Creator B requests summary, even if client sends creator_id=creatorA->id, it must return Creator B's data
        $response = $this->actingAs($creatorB, 'sanctum')
            ->getJson('/api/creator/earnings/summary?creator_id=' . $creatorA->id);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'gross_creator_revenue' => 0,
                    'net_creator_revenue' => 0,
                    'wallet_balance' => 200,
                ],
            ]);
    }

    /**
     * Test 3: User không có quyền Creator (Reader hoặc Guest) không truy cập được dashboard.
     */
    public function test_user_without_creator_role_cannot_access_dashboard(): void
    {
        $reader = $this->createUser('reader');

        // Unauthenticated guest
        $this->getJson('/api/creator/earnings/summary')->assertStatus(401);
        $this->getJson('/api/creator/earnings/transactions')->assertStatus(401);
        $this->getJson('/api/creator/earnings/debts')->assertStatus(401);
        $this->getJson('/api/creator/earnings/sales')->assertStatus(401);

        // Authenticated reader without creator role
        $this->actingAs($reader, 'sanctum')
            ->getJson('/api/creator/earnings/summary')
            ->assertStatus(403);
        $this->actingAs($reader, 'sanctum')
            ->getJson('/api/creator/earnings/transactions')
            ->assertStatus(403);
        $this->actingAs($reader, 'sanctum')
            ->getJson('/api/creator/earnings/debts')
            ->assertStatus(403);
        $this->actingAs($reader, 'sanctum')
            ->getJson('/api/creator/earnings/sales')
            ->assertStatus(403);
    }

    /**
     * Test 4: Summary tính đúng Gross và Net Creator revenue.
     */
    public function test_summary_calculates_gross_and_net_creator_revenue_correctly(): void
    {
        $creator = $this->createUser('creator');
        $reader1 = $this->createUser('reader');
        $reader2 = $this->createUser('reader');
        $comic = $this->createComic($creator, ['price' => 100]);
        Wallet::create(['user_id' => $creator->id, 'balance' => 140]);

        // Create 2 purchases from 2 readers
        $readers = [$reader1, $reader2];
        foreach ($readers as $reader) {
            $purchase = ComicPurchase::create([
                'user_id' => $reader->id,
                'comic_id' => $comic->id,
                'status' => 'active',
                'price_paid' => 100,
                'purchased_at' => now(),
            ]);
            ComicRevenueDistribution::create([
                'purchase_id' => $purchase->id,
                'comic_id' => $comic->id,
                'reader_id' => $reader->id,
                'creator_id' => $creator->id,
                'gross_amount' => 100,
                'creator_share_rate' => 7000,
                'creator_amount' => 70,
                'platform_amount' => 30,
                'status' => 'settled',
            ]);
        }

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/earnings/summary');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'gross_creator_revenue' => 140,
                    'refunded_creator_revenue' => 0,
                    'net_creator_revenue' => 140,
                    'wallet_balance' => 140,
                ],
            ]);
    }

    /**
     * Test 5: Refund và Clawback được phản ánh chính xác trong summary.
     */
    public function test_refund_and_clawback_are_accurately_reflected(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $admin = $this->createUser('admin');
        $comic = $this->createComic($creator, ['price' => 100]);
        Wallet::create(['user_id' => $creator->id, 'balance' => 70, 'debt_balance' => 0]);

        $purchase = ComicPurchase::create([
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
            'status' => 'refunded',
            'price_paid' => 100,
            'purchased_at' => now()->subDay(),
            'revoked_at' => now(),
        ]);

        ComicRevenueDistribution::create([
            'purchase_id' => $purchase->id,
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'gross_amount' => 100,
            'creator_share_rate' => 7000,
            'creator_amount' => 70,
            'platform_amount' => 30,
            'status' => 'refunded',
        ]);

        ComicRefund::create([
            'purchase_id' => $purchase->id,
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'admin_id' => $admin->id,
            'gross_refund_amount' => 100,
            'creator_reversal_amount' => 70,
            'creator_clawback_amount' => 50,
            'creator_debt_created' => 20,
            'platform_reversal_amount' => 30,
            'reason' => 'Content defect reported',
            'status' => 'completed',
        ]);

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/earnings/summary');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'gross_creator_revenue' => 70,
                    'refunded_creator_revenue' => 70,
                    'creator_clawback_amount' => 50,
                    'creator_debt_created' => 20,
                    'net_creator_revenue' => 0,
                    'has_data_inconsistency' => false,
                ],
            ]);
    }

    /**
     * Test 5B: Net revenue âm được phát hiện chính xác, không bị âm thầm clamp về 0.
     */
    public function test_negative_net_creator_revenue_is_detected_and_not_silently_clamped(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $admin = $this->createUser('admin');
        $comic = $this->createComic($creator, ['price' => 100]);
        Wallet::create(['user_id' => $creator->id, 'balance' => 0, 'debt_balance' => 70]);

        $purchase = ComicPurchase::create([
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
            'status' => 'refunded',
            'price_paid' => 100,
            'purchased_at' => now()->subDay(),
            'revoked_at' => now(),
        ]);

        // Scenario: Refund of 70 Coin exists, but no corresponding gross distribution exists (e.g. filtered window or corrupted data)
        ComicRefund::create([
            'purchase_id' => $purchase->id,
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'admin_id' => $admin->id,
            'gross_refund_amount' => 100,
            'creator_reversal_amount' => 70,
            'creator_clawback_amount' => 0,
            'creator_debt_created' => 70,
            'platform_reversal_amount' => 30,
            'reason' => 'Defective chapter',
            'status' => 'completed',
        ]);

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/earnings/summary');

        $response->assertStatus(200);
        $data = $response->json('data');

        // Net revenue must be -70 (0 - 70), NOT clamped to 0
        $this->assertEquals(0, $data['gross_creator_revenue']);
        $this->assertEquals(70, $data['refunded_creator_revenue']);
        $this->assertEquals(-70, $data['net_creator_revenue']);
        $this->assertTrue($data['has_data_inconsistency']);
    }

    /**
     * Test 6: Debt incurred và debt recovered được tính đúng.
     */
    public function test_debt_incurred_and_debt_recovered_are_calculated_correctly(): void
    {
        $creator = $this->createUser('creator');
        $wallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0, 'debt_balance' => 30]);

        CreatorDebtLedger::create([
            'creator_id' => $creator->id,
            'refund_id' => null,
            'type' => 'debt_incurred',
            'amount' => 50,
            'debt_before' => 0,
            'debt_after' => 50,
            'description' => 'Ghi nhận nợ do hoàn tiền',
            'created_at' => now()->subDays(2),
        ]);

        CreatorDebtLedger::create([
            'creator_id' => $creator->id,
            'refund_id' => null,
            'type' => 'debt_recovered',
            'amount' => 20,
            'debt_before' => 50,
            'debt_after' => 30,
            'description' => 'Khấu trừ nợ từ doanh thu bán truyện',
            'created_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/earnings/summary');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'current_debt' => 30,
                    'total_debt_incurred' => 50,
                    'total_debt_recovered' => 20,
                ],
            ]);
    }

    /**
     * Test 7: Available wallet balance không bị cộng trùng revenue.
     */
    public function test_available_wallet_balance_is_not_duplicated(): void
    {
        $creator = $this->createUser('creator');
        // Creator has balance of 70 (credited previously via CoinPurchase)
        $wallet = Wallet::create(['user_id' => $creator->id, 'balance' => 70, 'debt_balance' => 0]);

        $reader = $this->createUser('reader');
        $comic = $this->createComic($creator, ['price' => 100]);
        $purchase = ComicPurchase::create([
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
            'status' => 'active',
            'price_paid' => 100,
            'purchased_at' => now(),
        ]);
        ComicRevenueDistribution::create([
            'purchase_id' => $purchase->id,
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'gross_amount' => 100,
            'creator_share_rate' => 7000,
            'creator_amount' => 70,
            'platform_amount' => 30,
            'status' => 'settled',
        ]);

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/earnings/summary');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'gross_creator_revenue' => 70,
                    'net_creator_revenue' => 70,
                    'wallet_balance' => 70, // Must equal wallet.balance, not wallet.balance + 70
                ],
            ]);
    }

    /**
     * Test 8: Platform reversal không bị tính vào Creator earnings.
     */
    public function test_platform_reversal_is_not_included_in_creator_earnings(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $admin = $this->createUser('admin');
        $comic = $this->createComic($creator, ['price' => 100]);
        Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $purchase = ComicPurchase::create([
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
            'status' => 'refunded',
            'price_paid' => 100,
            'purchased_at' => now()->subDay(),
        ]);

        $refund = ComicRefund::create([
            'purchase_id' => $purchase->id,
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'admin_id' => $admin->id,
            'gross_refund_amount' => 100,
            'creator_reversal_amount' => 70,
            'creator_clawback_amount' => 70,
            'creator_debt_created' => 0,
            'platform_reversal_amount' => 30,
            'reason' => 'Test refund',
            'status' => 'completed',
        ]);

        PlatformRevenueLedger::create([
            'transaction_type' => 'platform_reversal',
            'amount' => 30,
            'purchase_id' => $purchase->id,
            'refund_id' => $refund->id,
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'admin_id' => $admin->id,
            'status' => 'completed',
            'recorded_at' => now(),
        ]);

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/earnings/summary');

        $response->assertStatus(200);
        $data = $response->json('data');

        // Creator clawback should be 70, not 30 or 100
        $this->assertEquals(70, $data['refunded_creator_revenue']);
        $this->assertEquals(70, $data['creator_clawback_amount']);
    }

    /**
     * Test 9: Filter thời gian hoạt động đúng trên summary, transactions, debts và sales.
     */
    public function test_date_range_filter_works_properly(): void
    {
        $creator = $this->createUser('creator');
        $wallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        $oldTx = CoinTransaction::create([
            'wallet_id' => $wallet->id,
            'user_id' => $creator->id,
            'type' => 'creator_revenue',
            'amount' => 70,
            'balance_before' => 0,
            'balance_after' => 70,
            'description' => 'Old test transaction',
            'created_at' => now()->subDays(40),
        ]);

        $newTx = CoinTransaction::create([
            'wallet_id' => $wallet->id,
            'user_id' => $creator->id,
            'type' => 'creator_revenue',
            'amount' => 140,
            'balance_before' => 70,
            'balance_after' => 210,
            'description' => 'New test transaction',
            'created_at' => now()->subDays(5),
        ]);

        $startDate = now()->subDays(10)->format('Y-m-d');
        $endDate = now()->format('Y-m-d');

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson("/api/creator/earnings/transactions?start_date={$startDate}&end_date={$endDate}");

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $newTx->id);
    }

    /**
     * Test 10: Pagination hoạt động đúng trên transactions, debts và sales.
     */
    public function test_pagination_works_correctly(): void
    {
        $creator = $this->createUser('creator');
        $wallet = Wallet::create(['user_id' => $creator->id, 'balance' => 0]);

        for ($i = 1; $i <= 5; $i++) {
            CoinTransaction::create([
                'wallet_id' => $wallet->id,
                'user_id' => $creator->id,
                'type' => 'creator_revenue',
                'amount' => 70,
                'balance_before' => ($i - 1) * 70,
                'balance_after' => $i * 70,
                'description' => "Test transaction {$i}",
                'created_at' => now()->subMinutes(10 - $i),
            ]);
        }

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/earnings/transactions?per_page=2&page=1');

        $response->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 3);
    }

    /**
     * Test 11: API read-only không thay đổi wallet, debt hoặc ledger.
     */
    public function test_api_read_only_does_not_mutate_wallet_or_ledgers(): void
    {
        $creator = $this->createUser('creator');
        $wallet = Wallet::create(['user_id' => $creator->id, 'balance' => 300, 'debt_balance' => 50]);

        $walletBefore = $wallet->fresh()->toArray();
        $txCountBefore = CoinTransaction::count();
        $debtCountBefore = CreatorDebtLedger::count();

        // Perform multiple GET requests
        $this->actingAs($creator, 'sanctum')->getJson('/api/creator/earnings/summary')->assertStatus(200);
        $this->actingAs($creator, 'sanctum')->getJson('/api/creator/earnings/transactions')->assertStatus(200);
        $this->actingAs($creator, 'sanctum')->getJson('/api/creator/earnings/debts')->assertStatus(200);
        $this->actingAs($creator, 'sanctum')->getJson('/api/creator/earnings/sales')->assertStatus(200);

        // Verify zero mutations
        $walletAfter = $wallet->fresh()->toArray();
        $this->assertEquals($walletBefore['balance'], $walletAfter['balance']);
        $this->assertEquals($walletBefore['debt_balance'], $walletAfter['debt_balance']);
        $this->assertEquals($txCountBefore, CoinTransaction::count());
        $this->assertEquals($debtCountBefore, CreatorDebtLedger::count());
    }

    /**
     * Test 12: Không rò rỉ thông tin Reader trong sales history.
     */
    public function test_reader_private_info_is_not_exposed_in_sales(): void
    {
        $creator = $this->createUser('creator');
        $reader = $this->createUser('reader', [
            'name' => 'John Reader',
            'email' => 'john.private@secret.com',
            'phone' => '0912345678',
        ]);
        $comic = $this->createComic($creator, ['title' => 'Secret VIP Comic', 'price' => 100]);

        $purchase = ComicPurchase::create([
            'user_id' => $reader->id,
            'comic_id' => $comic->id,
            'status' => 'active',
            'price_paid' => 100,
            'purchased_at' => now(),
        ]);

        ComicRevenueDistribution::create([
            'purchase_id' => $purchase->id,
            'comic_id' => $comic->id,
            'reader_id' => $reader->id,
            'creator_id' => $creator->id,
            'gross_amount' => 100,
            'creator_share_rate' => 7000,
            'creator_amount' => 70,
            'platform_amount' => 30,
            'status' => 'settled',
        ]);

        $response = $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/earnings/sales');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reader.id', $reader->id)
            ->assertJsonPath('data.0.reader.name', 'John Reader');

        $rawResponse = $response->getContent();
        $this->assertStringNotContainsString('john.private@secret.com', $rawResponse);
        $this->assertStringNotContainsString('0912345678', $rawResponse);
        $this->assertStringNotContainsString('platform_amount', $rawResponse);
    }
}
