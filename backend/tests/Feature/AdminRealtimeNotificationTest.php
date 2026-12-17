<?php

namespace Tests\Feature;

use App\Events\NotificationCreated;
use App\Models\Chapter;
use App\Models\ChapterImage;
use App\Models\Comic;
use App\Models\CreatorApplication;
use App\Models\ErrorFeedback;
use App\Models\Genre;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use App\Notifications\ChapterSubmittedForReviewNotification;
use App\Notifications\ComicChangesSubmittedNotification;
use App\Notifications\ComicSubmittedForReviewNotification;
use App\Notifications\CreatorApplicationSubmittedNotification;
use App\Notifications\ErrorFeedbackSubmittedNotification;
use App\Notifications\ReportSubmittedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\SubmitsCreatorCommitment;
use Tests\TestCase;

class AdminRealtimeNotificationTest extends TestCase
{
    use RefreshDatabase;
    use SubmitsCreatorCommitment;

    protected User $admin1;
    protected User $admin2;
    protected User $inactiveAdmin;
    protected User $regularUser;
    protected User $creator;
    protected Genre $genre;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin1 = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'name' => 'Admin One',
            'email' => 'admin1@bluetoon.com',
        ]);

        $this->admin2 = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'name' => 'Admin Two',
            'email' => 'admin2@bluetoon.com',
        ]);

        $this->inactiveAdmin = User::factory()->create([
            'role' => 'admin',
            'is_active' => false,
            'name' => 'Inactive Admin',
            'email' => 'inactive_admin@bluetoon.com',
        ]);

        $this->regularUser = User::factory()->create([
            'role' => 'reader',
            'is_active' => true,
            'name' => 'Reader Bob',
            'email' => 'bob@bluetoon.com',
            'email_verified_at' => now(),
        ]);

        $this->creator = User::factory()->create([
            'role' => 'creator',
            'is_active' => true,
            'name' => 'Creator Alice',
            'email' => 'alice@bluetoon.com',
            'email_verified_at' => now(),
        ]);

        $this->genre = Genre::create([
            'name' => 'Hành Động',
            'slug' => 'hanh-dong',
            'is_active' => true,
        ]);
    }

    /**
     * 1. Creator Application Submission creates notification & broadcasts to all active admins.
     */
    public function test_creator_application_submission_notifies_all_active_admins(): void
    {
        Event::fake([NotificationCreated::class]);

        $response = $this->actingAs($this->regularUser, 'sanctum')
            ->postJson('/api/creator-applications', [
                'pen_name' => 'Họa Sĩ Bob',
                'bio' => 'Tôi có 3 năm kinh nghiệm vẽ truyện tranh mạng.',
                'reason' => 'Muốn đăng tải tác phẩm phiêu lưu trên ComicAI.',
            ]);

        $response->assertStatus(201);
        $appId = $response->json('data.id');
        $this->assertNotNull($appId);

        // Verify notification created for both active admins, but NOT for inactive admin or regular user
        $this->assertEquals(1, $this->admin1->notifications()->where('type', CreatorApplicationSubmittedNotification::class)->count());
        $this->assertEquals(1, $this->admin2->notifications()->where('type', CreatorApplicationSubmittedNotification::class)->count());
        $this->assertEquals(0, $this->inactiveAdmin->notifications()->count());
        $this->assertEquals(0, $this->regularUser->notifications()->count());

        $notif1 = $this->admin1->notifications()->where('type', CreatorApplicationSubmittedNotification::class)->first();
        $this->assertEquals('creator_application_submitted', $notif1->data['kind']);
        $this->assertEquals("/admin/creator-applications/{$appId}", $notif1->data['target']['url']);
        $this->assertEquals('creator_application_moderation', $notif1->data['target']['type']);

        // Verify Event was dispatched for each active admin
        Event::assertDispatched(NotificationCreated::class, function ($event) {
            return $event->recipientId === $this->admin1->id
                && $event->notificationPayload['type'] === 'creator_application_submitted';
        });

        Event::assertDispatched(NotificationCreated::class, function ($event) {
            return $event->recipientId === $this->admin2->id
                && $event->notificationPayload['type'] === 'creator_application_submitted';
        });
    }

    /**
     * 2. Resubmitting a rejected application increments version and creates a NEW notification without dedupe collision.
     */
    public function test_resubmitting_application_creates_new_notification_with_new_version(): void
    {
        Event::fake([NotificationCreated::class]);

        // Create an initial application
        $app = CreatorApplication::create([
            'application_code' => 'CA-000001',
            'user_id' => $this->regularUser->id,
            'pen_name' => 'Bút Danh Cũ',
            'pen_name_canonical' => 'but-danh-cu',
            'bio' => 'Tiểu sử cũ',
            'reason' => 'Lý do cũ',
            'status' => 'rejected',
            'version' => 1,
            'rejection_reason' => 'Cần bổ sung tác phẩm mẫu',
        ]);

        $response = $this->actingAs($this->regularUser, 'sanctum')
            ->putJson("/api/creator-applications/{$app->id}/resubmit", [
                'pen_name' => 'Bút Danh Mới',
                'bio' => 'Đã cập nhật tiểu sử chi tiết và liên kết tranh.',
                'reason' => 'Nộp lại sau khi bổ sung portfolio.',
            ]);

        $response->assertStatus(200);

        // Version should be 2
        $this->assertEquals(2, $app->fresh()->version);

        // Verify notification exists with version 2
        $notif = $this->admin1->notifications()->where('type', CreatorApplicationSubmittedNotification::class)->first();
        $this->assertNotNull($notif);
        $this->assertEquals('Hồ sơ Creator nộp lại cần xét duyệt', $notif->data['title']);
        $this->assertEquals(2, $notif->data['meta']['version']);
        $this->assertTrue($notif->data['meta']['is_resubmission']);
    }

    /**
     * 3. Report submission creates notification & broadcasts to all active admins.
     */
    public function test_report_submission_notifies_all_active_admins(): void
    {
        Event::fake([NotificationCreated::class]);

        $post = Post::create([
            'user_id' => $this->creator->id,
            'content' => 'Nội dung bài viết để kiểm tra báo cáo.',
        ]);

        $response = $this->actingAs($this->regularUser, 'sanctum')
            ->postJson('/api/reports', [
                'reportable_type' => 'post',
                'reportable_id' => $post->id,
                'reason' => 'spam',
                'description' => 'Spam quảng cáo nhiều lần.',
            ]);

        $response->assertStatus(201);
        $reportId = $response->json('data.id');

        $this->assertEquals(1, $this->admin1->notifications()->where('type', ReportSubmittedNotification::class)->count());
        $this->assertEquals(1, $this->admin2->notifications()->where('type', ReportSubmittedNotification::class)->count());

        $notif = $this->admin1->notifications()->where('type', ReportSubmittedNotification::class)->first();
        $this->assertEquals('report_submitted', $notif->data['kind']);
        $this->assertEquals('report_moderation', $notif->data['target']['type']);
        $this->assertEquals('/admin/reports', $notif->data['target']['url']);
        $this->assertEquals($reportId, $notif->data['meta']['report_id']);

        // A second report for a different target creates a second separate notification
        $post2 = Post::create([
            'user_id' => $this->creator->id,
            'content' => 'Nội dung bài viết số 2.',
        ]);

        $res2 = $this->actingAs($this->regularUser, 'sanctum')
            ->postJson('/api/reports', [
                'reportable_type' => 'post',
                'reportable_id' => $post2->id,
                'reason' => 'harassment',
                'description' => 'Quấy rối người khác.',
            ]);
        $res2->assertStatus(201);

        $this->assertEquals(2, $this->admin1->notifications()->where('type', ReportSubmittedNotification::class)->count());
    }

    /**
     * 4. Creator submitting comic changes creates ComicChangesSubmittedNotification for admins.
     */
    public function test_submitting_comic_changes_notifies_all_active_admins(): void
    {
        Event::fake([NotificationCreated::class]);

        $comic = Comic::create([
            'title' => 'Truyện Đã Xuất Bản',
            'slug' => 'truyen-da-xuat-ban',
            'author_name' => 'Tác Giả Alice',
            'user_id' => $this->creator->id,
            'cover_path' => 'covers/published.webp',
            'status' => 'ongoing',
            'is_vip' => false,
            'price' => 0,
        ]);
        $comic->approval_status = 'approved';
        $comic->save();
        $comic->genres()->attach($this->genre->id);

        $response = $this->actingAs($this->creator, 'sanctum')
            ->patchJson("/api/creator/comics/{$comic->id}", [
                'title' => 'Truyện Đã Xuất Bản (Tiêu Đề Mới)',
                'description' => 'Mô tả nội dung mới cần được duyệt.',
            ]);

        $response->assertStatus(200);

        $this->assertEquals(1, $this->admin1->notifications()->where('type', ComicChangesSubmittedNotification::class)->count());
        $notif = $this->admin1->notifications()->where('type', ComicChangesSubmittedNotification::class)->first();
        $this->assertEquals('comic_changes_submitted', $notif->data['kind']);
        $this->assertEquals('comic_changes_moderation', $notif->data['target']['type']);
        $this->assertEquals('/admin/moderation/comics?type=changes', $notif->data['target']['url']);
    }

    /**
     * 5. Submitting single chapter for review creates ChapterSubmittedForReviewNotification for admins.
     */
    public function test_submitting_single_chapter_notifies_all_active_admins(): void
    {
        Event::fake([NotificationCreated::class]);

        $comic = Comic::create([
            'title' => 'Truyện Đang Tiến Hành',
            'slug' => 'truyen-dang-tien-hanh',
            'author_name' => 'Alice',
            'user_id' => $this->creator->id,
            'cover_path' => 'covers/ongoing.webp',
            'status' => 'ongoing',
            'is_vip' => false,
            'price' => 0,
        ]);
        $comic->approval_status = 'approved';
        $comic->save();
        $comic->genres()->attach($this->genre->id);

        $chapter = Chapter::create([
            'comic_id' => $comic->id,
            'chapter_number' => '1',
            'title' => 'Chương Khởi Đầu',
            'slug' => 'chuong-khoi-dau',
            'status' => 'draft',
            'views_count' => 0,
        ]);

        ChapterImage::create([
            'chapter_id' => $chapter->id,
            'page_number' => 1,
            'image_path' => 'chapters/page1.webp',
        ]);

        $response = $this->actingAs($this->creator, 'sanctum')
            ->postJson("/api/creator/chapters/{$chapter->id}/submit-review");

        $response->assertStatus(200);

        $this->assertEquals(1, $this->admin1->notifications()->where('type', ChapterSubmittedForReviewNotification::class)->count());
        $notif = $this->admin1->notifications()->where('type', ChapterSubmittedForReviewNotification::class)->first();
        $this->assertEquals('chapter_submitted_for_review', $notif->data['kind']);
        $this->assertEquals('chapter_moderation', $notif->data['target']['type']);
        $this->assertEquals('/admin/moderation/chapters', $notif->data['target']['url']);
        $this->assertEquals($chapter->id, $notif->data['meta']['chapter_id']);
    }

    /**
     * 6. Bulk chapter submissions generate distinct batch keys and do NOT collide on subsequent submissions.
     */
    public function test_bulk_chapter_submissions_generate_distinct_notifications_per_batch(): void
    {
        Event::fake([NotificationCreated::class]);

        $comic = Comic::create([
            'title' => 'Truyện Dài Tập',
            'slug' => 'truyen-dai-tap',
            'author_name' => 'Alice',
            'user_id' => $this->creator->id,
            'cover_path' => 'covers/long.webp',
            'status' => 'ongoing',
            'is_vip' => false,
            'price' => 0,
        ]);
        $comic->approval_status = 'approved';
        $comic->save();
        $comic->genres()->attach($this->genre->id);

        // Batch 1: Chapters 1 and 2
        $ch1 = Chapter::create([
            'comic_id' => $comic->id,
            'chapter_number' => '1',
            'title' => 'Chương 1',
            'slug' => 'chuong-1',
            'status' => 'draft',
            'views_count' => 0,
        ]);
        ChapterImage::create(['chapter_id' => $ch1->id, 'page_number' => 1, 'image_path' => 'p1.webp']);

        $ch2 = Chapter::create([
            'comic_id' => $comic->id,
            'chapter_number' => '2',
            'title' => 'Chương 2',
            'slug' => 'chuong-2',
            'status' => 'draft',
            'views_count' => 0,
        ]);
        ChapterImage::create(['chapter_id' => $ch2->id, 'page_number' => 1, 'image_path' => 'p2.webp']);

        $res1 = $this->actingAs($this->creator, 'sanctum')
            ->postJson("/api/creator/comics/{$comic->id}/chapters/bulk-submit-review", [
                'chapter_ids' => [$ch1->id, $ch2->id],
            ]);
        $res1->assertStatus(200);

        $this->assertEquals(1, $this->admin1->notifications()->where('type', ChapterSubmittedForReviewNotification::class)->count());

        // Batch 2: Chapters 3 and 4 submitted later (same count = 2 chapters, comic.updated_at not changed)
        $ch3 = Chapter::create([
            'comic_id' => $comic->id,
            'chapter_number' => '3',
            'title' => 'Chương 3',
            'slug' => 'chuong-3',
            'status' => 'draft',
            'views_count' => 0,
        ]);
        ChapterImage::create(['chapter_id' => $ch3->id, 'page_number' => 1, 'image_path' => 'p3.webp']);

        $ch4 = Chapter::create([
            'comic_id' => $comic->id,
            'chapter_number' => '4',
            'title' => 'Chương 4',
            'slug' => 'chuong-4',
            'status' => 'draft',
            'views_count' => 0,
        ]);
        ChapterImage::create(['chapter_id' => $ch4->id, 'page_number' => 1, 'image_path' => 'p4.webp']);

        $res2 = $this->actingAs($this->creator, 'sanctum')
            ->postJson("/api/creator/comics/{$comic->id}/chapters/bulk-submit-review", [
                'chapter_ids' => [$ch3->id, $ch4->id],
            ]);
        $res2->assertStatus(200);

        // Must create a second notification record without being deduplicated away
        $this->assertEquals(2, $this->admin1->notifications()->where('type', ChapterSubmittedForReviewNotification::class)->count());

        // Retrying with the same batch key does NOT create a duplicate notification (idempotent dedupe)
        $service = app(\App\Services\NotificationService::class);
        $service->notifyChaptersBulkSubmittedForReview($comic, $this->creator, 2, 'test-fixed-batch-1');
        $this->assertEquals(3, $this->admin1->notifications()->where('type', ChapterSubmittedForReviewNotification::class)->count());

        $service->notifyChaptersBulkSubmittedForReview($comic, $this->creator, 2, 'test-fixed-batch-1');
        // Count remains 3
        $this->assertEquals(3, $this->admin1->notifications()->where('type', ChapterSubmittedForReviewNotification::class)->count());
    }

    /**
     * 7. Error feedback submission creates notification & broadcasts to all active admins.
     */
    public function test_error_feedback_submission_notifies_all_active_admins(): void
    {
        Event::fake([NotificationCreated::class]);

        $response = $this->postJson('/api/error-feedback', [
            'error_code' => '500',
            'url' => 'http://localhost:5173/comics/slug-test',
            'description' => 'Gặp lỗi 500 khi bấm đọc chương truyện.',
        ]);

        $response->assertStatus(201);
        $feedbackId = $response->json('data.id');

        $this->assertEquals(1, $this->admin1->notifications()->where('type', ErrorFeedbackSubmittedNotification::class)->count());
        $notif = $this->admin1->notifications()->where('type', ErrorFeedbackSubmittedNotification::class)->first();
        $this->assertEquals('error_feedback_submitted', $notif->data['kind']);
        $this->assertEquals('error_feedback', $notif->data['target']['type']);
        $this->assertEquals('/admin/dashboard', $notif->data['target']['url']);
        $this->assertEquals($feedbackId, $notif->data['meta']['feedback_id']);
    }

    /**
     * 8. Validation failures do NOT create any notifications.
     */
    public function test_validation_failure_does_not_create_notification(): void
    {
        Event::fake([NotificationCreated::class]);

        $response = $this->actingAs($this->regularUser, 'sanctum')
            ->postJson('/api/creator-applications', [
                'pen_name' => '', // Invalid empty pen name
            ]);

        $response->assertStatus(422);
        $this->assertEquals(0, $this->admin1->notifications()->count());
        Event::assertNotDispatched(NotificationCreated::class);
    }

    /**
     * 9. Creator submitting new comic creates ComicSubmittedForReviewNotification for all active admins.
     */
    public function test_submitting_new_comic_notifies_all_active_admins(): void
    {
        Event::fake([NotificationCreated::class]);

        $comic = Comic::create([
            'title' => 'Truyện Mới Tinh Chờ Duyệt',
            'slug' => 'truyen-moi-tinh-cho-duyet',
            'author_name' => 'Alice',
            'user_id' => $this->creator->id,
            'cover_path' => 'covers/new.webp',
            'status' => 'ongoing',
            'is_vip' => false,
            'price' => 0,
        ]);
        $comic->genres()->attach($this->genre->id);

        $response = $this->actingAs($this->creator, 'sanctum')
            ->postJson("/api/creator/comics/{$comic->id}/submit-review");

        $response->assertStatus(200);

        $this->assertEquals(1, $this->admin1->notifications()->where('type', ComicSubmittedForReviewNotification::class)->count());
        $this->assertEquals(1, $this->admin2->notifications()->where('type', ComicSubmittedForReviewNotification::class)->count());
        $this->assertEquals(0, $this->inactiveAdmin->notifications()->count());

        $notif = $this->admin1->notifications()->where('type', ComicSubmittedForReviewNotification::class)->first();
        $this->assertEquals('comic_submitted_for_review', $notif->data['kind']);
        $this->assertEquals('/admin/moderation/comics?type=new', $notif->data['target']['url']);

        Event::assertDispatched(NotificationCreated::class, function ($event) {
            return $event->recipientId === $this->admin1->id
                && $event->notificationPayload['type'] === 'comic_submitted_for_review';
        });
    }

    /**
     * 10. Channel authorization strictly isolates user notification channels.
     */
    public function test_channel_authorization_blocks_unauthorized_users(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb' => [
                'driver' => 'reverb',
                'key' => 'test-reverb-key',
                'secret' => 'test-reverb-secret',
                'app_id' => '100001',
                'options' => [
                    'host' => 'localhost',
                    'port' => 8080,
                    'scheme' => 'http',
                    'useTLS' => false,
                ],
            ],
        ]);

        require base_path('routes/channels.php');

        // 1. Regular user CANNOT authorize admin channel (403 Forbidden)
        $resForbidden = $this->actingAs($this->regularUser, 'sanctum')
            ->postJson('/api/broadcasting/auth', [
                'channel_name' => 'private-chat.user.' . $this->admin1->id,
                'socket_id' => '1234.5678',
            ]);
        $resForbidden->assertForbidden();

        // 2. Inactive admin CANNOT authorize their own channel (403 Forbidden)
        $resInactive = $this->actingAs($this->inactiveAdmin, 'sanctum')
            ->postJson('/api/broadcasting/auth', [
                'channel_name' => 'private-chat.user.' . $this->inactiveAdmin->id,
                'socket_id' => '1234.5678',
            ]);
        $resInactive->assertForbidden();

        // 3. Active admin CAN authorize their own channel (200 OK)
        $resAllowed = $this->actingAs($this->admin1, 'sanctum')
            ->postJson('/api/broadcasting/auth', [
                'channel_name' => 'private-chat.user.' . $this->admin1->id,
                'socket_id' => '1234.5678',
            ]);
        $resAllowed->assertOk();
    }
}
