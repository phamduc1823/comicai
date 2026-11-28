<?php

namespace Tests\Feature;

use App\Events\NotificationCreated;
use App\Models\Comment;
use App\Models\CreatorProfile;
use App\Models\Post;
use App\Models\User;
use App\Notifications\AccountStatusChangedNotification;
use App\Notifications\ContentViolationWarningNotification;
use App\Notifications\CreatorPrivilegeChangedNotification;
use App\Services\CreatorManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class NotificationLifecyclePhase2Test extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $creator;
    protected User $reader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'name' => 'Super Admin',
            'email' => 'admin_phase2@bluetoon.com',
        ]);

        $this->creator = User::factory()->create([
            'role' => 'creator',
            'is_active' => true,
            'name' => 'Creator Charlie',
            'email' => 'creator_charlie@bluetoon.com',
        ]);

        $this->reader = User::factory()->create([
            'role' => 'reader',
            'is_active' => true,
            'name' => 'Reader Dave',
            'email' => 'reader_dave@bluetoon.com',
        ]);
    }

    public function test_admin_lock_and_unlock_account_creates_notification(): void
    {
        Event::fake([NotificationCreated::class]);

        // 1. Lock reader account
        $response = $this->actingAs($this->admin)->patchJson("/api/admin/users/{$this->reader->id}/toggle-active");
        $response->assertStatus(200);

        $this->assertFalse($this->reader->fresh()->is_active);

        // Verify DB notification created even when user is inactive
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->reader->getMorphClass(),
            'notifiable_id' => $this->reader->id,
            'type' => AccountStatusChangedNotification::class,
        ]);

        // 2. Unlock reader account
        $response2 = $this->actingAs($this->admin)->patchJson("/api/admin/users/{$this->reader->id}/toggle-active");
        $response2->assertStatus(200);

        $this->assertTrue($this->reader->fresh()->is_active);

        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            return $event->recipientId === (int) $this->reader->id
                && $event->notificationPayload['type'] === AccountStatusChangedNotification::KIND
                && str_contains($event->notificationPayload['title'], 'kích hoạt lại');
        });
    }

    public function test_admin_update_user_role_notifies_user(): void
    {
        Event::fake([NotificationCreated::class]);

        $response = $this->actingAs($this->admin)->patchJson("/api/admin/users/{$this->reader->id}/role", [
            'role' => 'creator',
        ]);
        $response->assertStatus(200);

        $this->assertEquals('creator', $this->reader->fresh()->role);

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->reader->getMorphClass(),
            'notifiable_id' => $this->reader->id,
            'type' => AccountStatusChangedNotification::class,
        ]);

        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            return $event->recipientId === (int) $this->reader->id
                && $event->notificationPayload['type'] === AccountStatusChangedNotification::KIND
                && str_contains($event->notificationPayload['body'], 'Creator');
        });
    }

    public function test_admin_revoke_creator_privileges_notifies_user(): void
    {
        Event::fake([NotificationCreated::class]);

        CreatorProfile::create([
            'user_id' => $this->creator->id,
            'creator_code' => 'CR-000001',
            'pen_name' => 'Charlie Author',
            'pen_name_canonical' => 'charlie-author',
            'status' => 'active',
        ]);

        $service = app(CreatorManagementService::class);
        $service->revokeCreator($this->admin, $this->creator->id, 'Vi phạm quy chế bản quyền tác giả');

        $this->assertEquals('reader', $this->creator->fresh()->role);

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->creator->getMorphClass(),
            'notifiable_id' => $this->creator->id,
            'type' => CreatorPrivilegeChangedNotification::class,
        ]);
    }

    public function test_admin_grant_reapply_notifies_user_via_database_and_realtime(): void
    {
        Event::fake([NotificationCreated::class]);

        CreatorProfile::create([
            'user_id' => $this->creator->id,
            'creator_code' => 'CR-000002',
            'pen_name' => 'Revoked Author',
            'pen_name_canonical' => 'revoked-author',
            'status' => 'revoked',
            'can_reapply' => false,
        ]);

        $service = app(CreatorManagementService::class);
        $service->grantReapply($this->admin, $this->creator->id, 'Đã giải trình và khắc phục vi phạm thành công');

        $this->assertTrue((bool) $this->creator->creatorProfile->fresh()->can_reapply);

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->creator->getMorphClass(),
            'notifiable_id' => $this->creator->id,
            'type' => CreatorPrivilegeChangedNotification::class,
        ]);

        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event) {
            return $event->recipientId === (int) $this->creator->id
                && $event->notificationPayload['type'] === CreatorPrivilegeChangedNotification::KIND
                && str_contains($event->notificationPayload['body'], 'khắc phục vi phạm');
        });
    }

    public function test_admin_deleting_user_post_warns_author_but_self_delete_does_not(): void
    {
        Event::fake([NotificationCreated::class]);

        $post = Post::create([
            'user_id' => $this->creator->id,
            'title' => 'Inappropriate Post',
            'content' => 'Inappropriate content',
            'status' => 'published',
        ]);

        // 1. Admin deletes creator's post
        $response = $this->actingAs($this->admin)->deleteJson("/api/posts/{$post->id}");
        $response->assertStatus(200);

        // Creator receives ContentViolationWarningNotification
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $this->creator->getMorphClass(),
            'notifiable_id' => $this->creator->id,
            'type' => ContentViolationWarningNotification::class,
        ]);

        // 2. Self delete post: no self-warning
        $ownPost = Post::create([
            'user_id' => $this->reader->id,
            'title' => 'Own Post',
            'content' => 'Normal post',
            'status' => 'published',
        ]);

        $this->actingAs($this->reader)->deleteJson("/api/posts/{$ownPost->id}")->assertStatus(200);

        $this->assertDatabaseMissing('notifications', [
            'notifiable_type' => $this->reader->getMorphClass(),
            'notifiable_id' => $this->reader->id,
            'type' => ContentViolationWarningNotification::class,
        ]);
    }
}
