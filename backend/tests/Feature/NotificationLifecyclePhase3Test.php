<?php

namespace Tests\Feature;

use App\Events\NotificationCreated;
use App\Models\Chapter;
use App\Models\Comic;
use App\Models\Follow;
use App\Models\User;
use App\Notifications\ChapterSubmittedForReviewNotification;
use App\Notifications\ComicSubmittedForReviewNotification;
use App\Notifications\NewChapterPublishedNotification;
use App\Notifications\SystemBroadcastNotification;
use App\Notifications\UserFollowedNotification;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class NotificationLifecyclePhase3Test extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $creator;
    protected User $reader1;
    protected User $reader2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'name' => 'Admin Boss',
            'email' => 'admin_phase3@bluetoon.com',
        ]);

        $this->creator = User::factory()->create([
            'role' => 'creator',
            'is_active' => true,
            'name' => 'Creator Author',
            'email' => 'creator_phase3@bluetoon.com',
        ]);

        $this->reader1 = User::factory()->create([
            'role' => 'reader',
            'is_active' => true,
            'name' => 'Reader Bob',
            'email' => 'reader_bob@bluetoon.com',
        ]);

        $this->reader2 = User::factory()->create([
            'role' => 'reader',
            'is_active' => true,
            'name' => 'Reader Dave',
            'email' => 'reader_dave3@bluetoon.com',
        ]);
    }

    public function test_user_follow_notifies_target_user_via_database_and_realtime(): void
    {
        Event::fake([NotificationCreated::class]);

        $response = $this->actingAs($this->reader1)->postJson("/api/users/{$this->creator->id}/follow");
        $response->assertStatus(200);

        // Verify database notification exists for target user
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->creator->getMorphClass(),
            'notifiable_id' => $this->creator->id,
            'type' => UserFollowedNotification::class,
        ]);

        // Verify broadcast event dispatched
        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            return $event->recipientId === (int) $this->creator->id
                && $event->notificationPayload['type'] === UserFollowedNotification::KIND
                && str_contains($event->notificationPayload['body'], 'Reader Bob');
        });
    }

    public function test_system_broadcast_notifies_online_users_via_realtime(): void
    {
        Event::fake([NotificationCreated::class]);

        $response = $this->actingAs($this->admin)->postJson('/api/admin/notifications/broadcast', [
            'title' => 'Bảo trì hệ thống định kỳ',
            'message' => 'Hệ thống sẽ bảo trì từ 0h đến 2h sáng mai.',
            'target_audience' => 'all',
            'broadcast_type' => 'maintenance',
            'action_url' => '/',
        ]);
        $response->assertStatus(200);

        // Verify notifications saved in database for active users
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->reader1->getMorphClass(),
            'notifiable_id' => $this->reader1->id,
            'type' => SystemBroadcastNotification::class,
        ]);

        // Verify broadcast event was dispatched
        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            return $event->recipientId === (int) $this->reader1->id
                && $event->notificationPayload['type'] === 'system_broadcast';
        });
    }

    public function test_creator_cancels_comic_review_marks_admin_pending_notification_dismissed(): void
    {
        $comic = Comic::create([
            'user_id' => $this->creator->id,
            'title' => 'Comic Pending Cancel',
            'slug' => 'comic-pending-cancel',
            'cover_path' => 'comics/covers/cancel.jpg',
            'author_name' => 'Creator Author',
            'status' => 'ongoing',
            'age_rating' => 'all',
        ]);
        $comic->approval_status = 'pending';
        $comic->save();

        // Admin received pending notification
        app(NotificationService::class)->notifyComicSubmittedForReview($comic, $this->creator, 0);

        $adminNotification = $this->admin->notifications()
            ->where('type', ComicSubmittedForReviewNotification::class)
            ->first();

        $this->assertNotNull($adminNotification);
        $this->assertNull($adminNotification->read_at);

        // Creator cancels review
        $response = $this->actingAs($this->creator)->postJson("/api/creator/comics/{$comic->id}/cancel-review");
        $response->assertStatus(200);

        // Verify admin notification is now dismissed (read_at set and title marked)
        $adminNotification->refresh();
        $this->assertNotNull($adminNotification->read_at);
        $this->assertTrue($adminNotification->data['is_canceled']);
        $this->assertStringContainsString('Đã rút yêu cầu', $adminNotification->data['title']);
    }

    public function test_creator_cancels_chapter_review_marks_admin_notification_dismissed(): void
    {
        $comic = Comic::create([
            'user_id' => $this->creator->id,
            'title' => 'Parent Comic',
            'slug' => 'parent-comic',
            'cover_path' => 'comics/covers/parent.jpg',
            'author_name' => 'Creator Author',
            'status' => 'ongoing',
            'age_rating' => 'all',
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        $chapter = Chapter::create([
            'comic_id' => $comic->id,
            'chapter_number' => 1,
            'title' => 'Chapter to Cancel',
            'slug' => 'chapter-to-cancel',
            'status' => 'pending',
            'price' => 0,
        ]);

        app(NotificationService::class)->notifyChapterSubmittedForReview($comic, $chapter, $this->creator);

        $adminNotification = $this->admin->notifications()
            ->where('type', ChapterSubmittedForReviewNotification::class)
            ->first();

        $this->assertNotNull($adminNotification);
        $this->assertNull($adminNotification->read_at);

        // Creator cancels review
        $response = $this->actingAs($this->creator)->postJson("/api/creator/chapters/{$chapter->id}/cancel-review");
        $response->assertStatus(200);

        $adminNotification->refresh();
        $this->assertNotNull($adminNotification->read_at);
        $this->assertTrue($adminNotification->data['is_canceled']);
        $this->assertStringContainsString('Đã rút yêu cầu', $adminNotification->data['title']);
    }

    public function test_publishing_chapter_notifies_comic_followers(): void
    {
        Event::fake([NotificationCreated::class]);

        $comic = Comic::create([
            'user_id' => $this->creator->id,
            'title' => 'Followed Comic',
            'slug' => 'followed-comic',
            'cover_path' => 'comics/covers/followed.jpg',
            'author_name' => 'Creator Author',
            'status' => 'ongoing',
            'age_rating' => 'all',
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        $chapter = Chapter::create([
            'comic_id' => $comic->id,
            'chapter_number' => 1,
            'title' => 'First Chapter',
            'slug' => 'first-chapter',
            'status' => 'pending',
            'price' => 0,
        ]);

        // Reader follows comic
        Follow::create([
            'user_id' => $this->reader1->id,
            'comic_id' => $comic->id,
        ]);

        // Admin approves chapter
        $response = $this->actingAs($this->admin)->postJson("/api/admin/moderation/chapters/{$chapter->id}/approve");
        $response->assertStatus(200);

        // Follower receives NewChapterPublishedNotification
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->reader1->getMorphClass(),
            'notifiable_id' => $this->reader1->id,
            'type' => NewChapterPublishedNotification::class,
        ]);

        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            return $event->recipientId === (int) $this->reader1->id
                && $event->notificationPayload['type'] === NewChapterPublishedNotification::KIND
                && str_contains($event->notificationPayload['title'], 'Followed Comic');
        });
    }
}
