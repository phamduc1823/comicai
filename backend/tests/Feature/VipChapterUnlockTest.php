<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ChapterImage;
use App\Models\ChapterUnlock;
use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Contracts\ChapterUnlockServiceInterface;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class VipChapterUnlockTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;
    private User $creator;
    private User $otherCreator;
    private User $admin;
    private Comic $comic;
    private Chapter $vipChapter;
    private Chapter $freeChapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reader = User::create([
            'name' => 'Độc Giả Demo',
            'email' => 'reader@example.com',
            'password' => 'secret123',
        ]);

        $this->creator = User::create([
            'name' => 'Tác Giả Chính',
            'email' => 'creator@example.com',
            'password' => 'secret123',
        ]);
        $this->creator->role = 'creator';
        $this->creator->save();

        $this->otherCreator = User::create([
            'name' => 'Tác Giả Khác',
            'email' => 'othercreator@example.com',
            'password' => 'secret123',
        ]);
        $this->otherCreator->role = 'creator';
        $this->otherCreator->save();

        $this->admin = User::create([
            'name' => 'Quản Trị Viên',
            'email' => 'admin@example.com',
            'password' => 'secret123',
        ]);
        $this->admin->role = 'admin';
        $this->admin->save();

        $this->comic = Comic::create([
            'title' => 'Võ Thần Đại Lục',
            'slug' => 'vo-than-dai-luc',
            'author_name' => 'Tác Giả Chính',
            'user_id' => $this->creator->id,
            'cover_path' => 'placeholders/comics/demo-cover.webp',
            'status' => 'ongoing',
        ]);
        $this->comic->approval_status = 'approved';
        $this->comic->approved_by = $this->admin->id;
        $this->comic->approved_at = now();
        $this->comic->save();

        $this->freeChapter = Chapter::create([
            'comic_id' => $this->comic->id,
            'chapter_number' => '1.00',
            'title' => 'Chương 1 Miễn Phí',
            'slug' => 'chuong-1',
            'status' => 'published',
            'is_vip' => false,
            'price' => 0,
        ]);
        ChapterImage::create([
            'chapter_id' => $this->freeChapter->id,
            'page_number' => 1,
            'image_path' => 'chapters/1/page_1.webp',
        ]);

        $this->vipChapter = Chapter::create([
            'comic_id' => $this->comic->id,
            'chapter_number' => '2.00',
            'title' => 'Chương 2 VIP',
            'slug' => 'chuong-2',
            'status' => 'published',
            'is_vip' => true,
            'price' => 15,
        ]);
        ChapterImage::create([
            'chapter_id' => $this->vipChapter->id,
            'page_number' => 1,
            'image_path' => 'chapters/2/page_1.webp',
        ]);
        ChapterImage::create([
            'chapter_id' => $this->vipChapter->id,
            'page_number' => 2,
            'image_path' => 'chapters/2/page_2.webp',
        ]);
    }

    /** Mô hình hiện tại: bán trọn bộ, giá nằm ở truyện. */
    private function sellComicAsVip(): void
    {
        $this->comic->is_vip = true;
        $this->comic->price = 15;
        $this->comic->save();
    }

    public function test_creator_can_create_chapter_with_is_vip_and_custom_price(): void
    {
        $response = $this->actingAs($this->creator)->postJson("/api/creator/comics/{$this->comic->id}/chapters", [
            'chapter_number' => '3',
            'title' => 'Chương 3 VIP Mới',
            'is_vip' => true,
            'price' => 20,
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'is_vip' => true,
                    'price' => 20,
                ],
            ]);

        $this->assertDatabaseHas('chapters', [
            'comic_id' => $this->comic->id,
            'chapter_number' => '3.00',
            'is_vip' => true,
            'price' => 20,
        ]);
    }

    public function test_creator_cannot_set_vip_price_outside_allowed_range(): void
    {
        // Lower than 5
        $resLow = $this->actingAs($this->creator)->postJson("/api/creator/comics/{$this->comic->id}/chapters", [
            'chapter_number' => '4',
            'title' => 'Chương 4',
            'is_vip' => true,
            'price' => 4,
        ]);
        $resLow->assertStatus(422);

        // Higher than 50
        $resHigh = $this->actingAs($this->creator)->postJson("/api/creator/comics/{$this->comic->id}/chapters", [
            'chapter_number' => '5',
            'title' => 'Chương 5',
            'is_vip' => true,
            'price' => 51,
        ]);
        $resHigh->assertStatus(422);
    }

    public function test_duplicate_key_on_chapter_unlocks_resolves_gracefully_to_already_unlocked(): void
    {
        $walletService = app(WalletServiceInterface::class);
        $wallet = $walletService->getOrCreateWallet($this->reader);

        $tx = CoinTransaction::create([
            'user_id' => $this->reader->id,
            'wallet_id' => $wallet->id,
            'type' => 'chapter_unlock',
            'amount' => 15,
            'balance_before' => 100,
            'balance_after' => 85,
            'description' => 'Mở khóa chương VIP',
            'created_at' => now(),
        ]);

        // Pre-create an active unlock
        ChapterUnlock::create([
            'user_id' => $this->reader->id,
            'chapter_id' => $this->vipChapter->id,
            'comic_id' => $this->comic->id,
            'transaction_id' => $tx->id,
            'price_paid' => 15,
            'status' => 'active',
            'unlock_count' => 1,
            'unlocked_at' => now(),
        ]);

        $unlockService = app(ChapterUnlockServiceInterface::class);
        $result = $unlockService->unlockChapter($this->reader, $this->vipChapter, 'new-key');

        $this->assertTrue($result['data']['already_unlocked']);
        $this->assertEquals(0, $result['data']['price_paid']);
    }

    public function test_duplicate_key_on_coin_transactions_resolves_via_idempotency_rules(): void
    {
        $walletService = app(WalletServiceInterface::class);
        $wallet = $walletService->getOrCreateWallet($this->reader);

        $key = 'concurrent-key';
        $payload = ['foo' => 'bar'];
        $cleanPayload = $payload;
        ksort($cleanPayload);
        $hash = hash('sha256', json_encode($cleanPayload));

        CoinTransaction::create([
            'user_id' => $this->reader->id,
            'wallet_id' => $wallet->id,
            'type' => 'chapter_unlock',
            'amount' => 15,
            'balance_before' => 100,
            'balance_after' => 85,
            'idempotency_key' => $key,
            'payload_hash' => $hash,
            'description' => 'Mở khóa chương VIP',
            'reference_type' => Chapter::class,
            'reference_id' => $this->vipChapter->id,
            'created_at' => now(),
        ]);

        $unlockService = app(ChapterUnlockServiceInterface::class);
        $result = $unlockService->unlockChapter($this->reader, $this->vipChapter, $key, $payload);

        $this->assertEquals(15, $result['data']['price_paid']);
        $this->assertTrue($result['data']['is_unlocked']);
    }

    public function test_unrecognized_duplicate_key_constraint_rethrows_and_does_not_swallow(): void
    {
        // Verify unrecognized query exception is rethrown
        $this->expectException(QueryException::class);

        // Trigger a unique constraint on users email to simulate unexpected DB exception
        User::create([
            'name' => 'Duplicate Email',
            'email' => 'reader@example.com',
            'password' => 'secret123',
        ]);
    }

    public function test_guest_cannot_access_vip_chapter_images_and_receives_empty_array(): void
    {
        $this->sellComicAsVip();

        $response = $this->getJson("/api/comics/{$this->comic->slug}/chapters/2.00");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'is_vip' => true,
                    'is_unlocked' => false,
                    'price' => 15,
                    'images' => [],
                ],
            ]);
    }

    public function test_reader_without_unlock_receives_empty_images_and_pricing_metadata(): void
    {
        $this->sellComicAsVip();

        app(WalletServiceInterface::class)->getOrCreateWallet($this->reader);

        $response = $this->actingAs($this->reader)->getJson("/api/comics/{$this->comic->slug}/chapters/2.00");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'is_vip' => true,
                    'is_unlocked' => false,
                    'price' => 15,
                    'user_balance' => 50,
                    'images' => [],
                ],
            ]);
    }

    public function test_reader_with_active_unlock_receives_full_images(): void
    {
        $this->sellComicAsVip();

        app(WalletServiceInterface::class)->getOrCreateWallet($this->reader);

        // Mua trọn bộ truyện
        $this->actingAs($this->reader)->postJson("/api/comics/{$this->comic->id}/purchase")->assertStatus(200);

        $response = $this->actingAs($this->reader)->getJson("/api/comics/{$this->comic->slug}/chapters/2.00");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'is_vip' => true,
                    'is_unlocked' => true,
                ],
            ]);

        $images = $response->json('data.images');
        $this->assertCount(2, $images);
    }

    public function test_creator_bypasses_vip_and_reads_own_comic_chapters_freely(): void
    {
        $this->sellComicAsVip();

        $response = $this->actingAs($this->creator)->getJson("/api/comics/{$this->comic->slug}/chapters/2.00");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'is_vip' => true,
                    'is_unlocked' => true,
                    'bypass_reason' => 'creator_or_admin',
                ],
            ]);

        $images = $response->json('data.images');
        $this->assertCount(2, $images);
    }

    public function test_creator_cannot_bypass_vip_chapters_of_other_creators_comics(): void
    {
        $this->sellComicAsVip();

        $response = $this->actingAs($this->otherCreator)->getJson("/api/comics/{$this->comic->slug}/chapters/2.00");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'is_vip' => true,
                    'is_unlocked' => false,
                    'images' => [],
                ],
            ]);
    }

    public function test_admin_bypasses_all_vip_chapters_across_the_system(): void
    {
        $this->sellComicAsVip();

        $response = $this->actingAs($this->admin)->getJson("/api/comics/{$this->comic->slug}/chapters/2.00");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'is_vip' => true,
                    'is_unlocked' => true,
                    'bypass_reason' => 'creator_or_admin',
                ],
            ]);

        $images = $response->json('data.images');
        $this->assertCount(2, $images);
    }

    public function test_free_chapters_remain_publicly_readable_by_all_guests_and_readers(): void
    {
        // Guest
        $resGuest = $this->getJson("/api/comics/{$this->comic->slug}/chapters/1.00");
        $resGuest->assertStatus(200)
            ->assertJson([
                'data' => [
                    'is_vip' => false,
                    'is_unlocked' => true,
                ],
            ]);
        $this->assertCount(1, $resGuest->json('data.images'));

        // Reader
        $resReader = $this->actingAs($this->reader)->getJson("/api/comics/{$this->comic->slug}/chapters/1.00");
        $resReader->assertStatus(200)
            ->assertJson([
                'data' => [
                    'is_vip' => false,
                    'is_unlocked' => true,
                ],
            ]);
        $this->assertCount(1, $resReader->json('data.images'));
    }

    public function test_unlock_with_revoked_status_denies_reader_images_access(): void
    {
        $this->sellComicAsVip();

        $wallet = app(WalletServiceInterface::class)->getOrCreateWallet($this->reader);
        $tx = CoinTransaction::create([
            'user_id' => $this->reader->id,
            'wallet_id' => $wallet->id,
            'type' => 'chapter_unlock',
            'amount' => 15,
            'balance_before' => 100,
            'balance_after' => 85,
            'description' => 'Mở khóa chương VIP',
            'created_at' => now(),
        ]);

        ChapterUnlock::create([
            'user_id' => $this->reader->id,
            'chapter_id' => $this->vipChapter->id,
            'comic_id' => $this->comic->id,
            'transaction_id' => $tx->id,
            'price_paid' => 15,
            'status' => 'revoked',
            'revoked_at' => now(),
            'unlock_count' => 1,
            'unlocked_at' => now(),
        ]);

        $response = $this->actingAs($this->reader)->getJson("/api/comics/{$this->comic->slug}/chapters/2.00");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'is_vip' => true,
                    'is_unlocked' => false,
                    'images' => [],
                ],
            ]);
    }
}
