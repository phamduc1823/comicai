<?php

namespace Tests\Feature;

use App\Events\NotificationCreated;
use App\Models\Chapter;
use App\Models\ChapterUnlock;
use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\Genre;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\ComicChangesReviewResultNotification;
use App\Notifications\ContentViolationWarningNotification;
use App\Notifications\ReportProcessedNotification;
use App\Notifications\WalletRefundNotification;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class NotificationLifecyclePhase1Test extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $creator;
    protected User $reader;
    protected Genre $genre;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'name' => 'Admin Moderator',
            'email' => 'admin_mod@bluetoon.com',
        ]);

        $this->creator = User::factory()->create([
            'role' => 'creator',
            'is_active' => true,
            'name' => 'Creator Author',
            'email' => 'creator_author@bluetoon.com',
        ]);

        $this->reader = User::factory()->create([
            'role' => 'reader',
            'is_active' => true,
            'name' => 'Reader Alice',
            'email' => 'alice@bluetoon.com',
        ]);

        $this->genre = Genre::create([
            'name' => 'Hành Động',
            'slug' => 'hanh-dong',
        ]);
    }

    public function test_admin_approve_changes_notifies_creator_via_database_and_realtime(): void
    {
        Event::fake([NotificationCreated::class]);

        $comic = Comic::create([
            'user_id' => $this->creator->id,
            'title' => 'Original Title',
            'slug' => 'original-title',
            'cover_path' => 'comics/covers/original.jpg',
            'author_name' => 'Creator Author',
            'status' => 'ongoing',
            'age_rating' => 'all',
            'pending_changes' => [
                'title' => 'Updated Comic Title',
                'description' => 'Updated description content.',
            ],
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        $response = $this->actingAs($this->admin)->postJson("/api/admin/moderation/comics/{$comic->id}/approve-changes");
        $response->assertStatus(200);

        // Verify comic is updated and pending_changes cleared
        $this->assertDatabaseHas('comics', [
            'id' => $comic->id,
            'title' => 'Updated Comic Title',
            'pending_changes' => null,
        ]);

        // Verify creator received ComicChangesReviewResultNotification in database
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->creator->getMorphClass(),
            'notifiable_id' => $this->creator->id,
            'type' => ComicChangesReviewResultNotification::class,
        ]);

        // Verify Event broadcast
        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            return $event->recipientId === (int) $this->creator->id
                && $event->notificationPayload['type'] === ComicChangesReviewResultNotification::KIND
                && str_contains($event->notificationPayload['body'], 'đã được phê duyệt');
        });
    }

    public function test_admin_reject_changes_notifies_creator_with_reason(): void
    {
        Event::fake([NotificationCreated::class]);

        $comic = Comic::create([
            'user_id' => $this->creator->id,
            'title' => 'Comic for Rejection',
            'slug' => 'comic-for-rejection',
            'cover_path' => 'comics/covers/reject.jpg',
            'author_name' => 'Creator Author',
            'status' => 'ongoing',
            'age_rating' => 'all',
            'pending_changes' => [
                'title' => 'Proposed Invalid Title',
            ],
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        $response = $this->actingAs($this->admin)->postJson("/api/admin/moderation/comics/{$comic->id}/reject-changes", [
            'rejection_reason' => 'Tiêu đề đề xuất không phù hợp chuẩn mực.',
        ]);
        $response->assertStatus(200);

        // Verify creator received notification with reason
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->creator->getMorphClass(),
            'notifiable_id' => $this->creator->id,
            'type' => ComicChangesReviewResultNotification::class,
        ]);

        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            return $event->recipientId === (int) $this->creator->id
                && $event->notificationPayload['type'] === ComicChangesReviewResultNotification::KIND
                && str_contains($event->notificationPayload['body'], 'không phù hợp');
        });
    }

    public function test_admin_resolve_report_notifies_reporter_and_content_owner_without_leaking_identity(): void
    {
        Event::fake([NotificationCreated::class]);

        $post = Post::create([
            'user_id' => $this->creator->id,
            'title' => 'Community Post',
            'content' => 'Some content that gets reported',
            'status' => 'published',
        ]);

        $report = Report::create([
            'reporter_id' => $this->reader->id,
            'reportable_type' => 'post',
            'reportable_id' => $post->id,
            'reason' => 'Ngôn từ kích động thù địch',
            'status' => 'pending',
        ]);

        $response = $this->actingAs($this->admin)->putJson("/api/admin/reports/{$report->id}", [
            'status' => 'resolved',
            'admin_notes' => 'INTERNAL ADMIN ONLY: Confirmed hate speech violation.',
        ]);
        $response->assertStatus(200);

        // 1. Reporter receives ReportProcessedNotification
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->reader->getMorphClass(),
            'notifiable_id' => $this->reader->id,
            'type' => ReportProcessedNotification::class,
        ]);

        // 2. Post author receives ContentViolationWarningNotification
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->creator->getMorphClass(),
            'notifiable_id' => $this->creator->id,
            'type' => ContentViolationWarningNotification::class,
        ]);

        // 3. Verify anonymity: Content owner's notification NEVER contains reporter info or admin notes
        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            if ($event->recipientId === (int) $this->creator->id) {
                $payload = $event->notificationPayload;
                $this->assertArrayNotHasKey('reporter_id', $payload);
                $this->assertArrayNotHasKey('reporter_name', $payload);
                $this->assertStringNotContainsString('INTERNAL ADMIN ONLY', json_encode($payload));
                $this->assertStringNotContainsString($this->reader->name, json_encode($payload));
                return $payload['type'] === ContentViolationWarningNotification::KIND;
            }
            return true;
        });
    }

    public function test_admin_dismiss_report_notifies_reporter_and_does_not_warn_owner(): void
    {
        Event::fake([NotificationCreated::class]);

        $post = Post::create([
            'user_id' => $this->creator->id,
            'title' => 'Harmless Post',
            'content' => 'Safe content',
            'status' => 'published',
        ]);

        $report = Report::create([
            'reporter_id' => $this->reader->id,
            'reportable_type' => 'post',
            'reportable_id' => $post->id,
            'reason' => 'Báo cáo sai căn cứ',
            'status' => 'pending',
        ]);

        $response = $this->actingAs($this->admin)->putJson("/api/admin/reports/{$report->id}", [
            'status' => 'dismissed',
            'admin_notes' => 'INTERNAL: No violation found.',
        ]);
        $response->assertStatus(200);

        // Reporter notified
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->reader->getMorphClass(),
            'notifiable_id' => $this->reader->id,
            'type' => ReportProcessedNotification::class,
        ]);

        // Owner NOT warned
        $this->assertDatabaseMissing('notifications', [
            'notifiable_type' => $this->creator->getMorphClass(),
            'notifiable_id' => $this->creator->id,
            'type' => ContentViolationWarningNotification::class,
        ]);
    }

    public function test_admin_refund_vip_notifies_reader_with_refund_amount_and_reason(): void
    {
        Event::fake([NotificationCreated::class]);

        $comic = Comic::create([
            'user_id' => $this->creator->id,
            'title' => 'VIP Comic',
            'slug' => 'vip-comic',
            'cover_path' => 'comics/covers/vip.jpg',
            'author_name' => 'VIP Author',
            'status' => 'ongoing',
            'age_rating' => 'all',
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        $chapter = Chapter::create([
            'comic_id' => $comic->id,
            'chapter_number' => 1,
            'title' => 'VIP Chapter 1',
            'slug' => 'vip-chapter-1',
            'status' => 'published',
            'price' => 50,
        ]);

        $wallet = Wallet::create([
            'user_id' => $this->reader->id,
            'balance' => 100,
        ]);

        $originalTx = CoinTransaction::create([
            'user_id' => $this->reader->id,
            'wallet_id' => $wallet->id,
            'type' => 'chapter_unlock',
            'amount' => 50,
            'balance_before' => 150,
            'balance_after' => 100,
            'reference_type' => Chapter::class,
            'reference_id' => $chapter->id,
            'description' => 'Mở khóa chương VIP',
        ]);

        $unlock = ChapterUnlock::create([
            'user_id' => $this->reader->id,
            'comic_id' => $comic->id,
            'chapter_id' => $chapter->id,
            'transaction_id' => $originalTx->id,
            'price_paid' => 50,
            'status' => 'active',
            'unlocked_at' => now(),
        ]);

        $response = $this->actingAs($this->admin)->postJson('/api/admin/vip/refund', [
            'transaction_id' => $originalTx->id,
            'reason' => 'Chương bị lỗi hình ảnh, hoàn lại Coin cho người dùng',
        ]);
        $response->assertStatus(200);

        // Verify balance refunded to 150
        $this->assertEquals(150, $wallet->fresh()->balance);

        // Verify unlock revoked
        $this->assertEquals('revoked', $unlock->fresh()->status);

        // Verify Reader received WalletRefundNotification in database
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->reader->getMorphClass(),
            'notifiable_id' => $this->reader->id,
            'type' => WalletRefundNotification::class,
        ]);

        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            return $event->recipientId === (int) $this->reader->id
                && $event->notificationPayload['type'] === WalletRefundNotification::KIND
                && str_contains($event->notificationPayload['body'], '50 Coin')
                && str_contains($event->notificationPayload['body'], 'Chương bị lỗi hình ảnh');
        });
    }
}
