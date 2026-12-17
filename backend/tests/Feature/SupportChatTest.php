<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_messages_support_without_seeing_the_admin_name(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'name' => 'Tên Thật Quản Trị']);
        $reader = User::factory()->create(['role' => 'reader', 'is_active' => true]);

        $this->actingAs($reader)->getJson('/api/chat/support')->assertOk()
            ->assertJsonPath('data.recipient.id', $admin->id)
            ->assertJsonPath('data.recipient.name', 'Hỗ trợ hệ thống')
            ->assertJsonPath('data.conversation', null)
            ->assertDontSee('Tên Thật');
        $this->assertSame(0, Conversation::count());

        $this->postJson("/api/chat/direct/{$admin->id}/messages", ['body' => 'Cần hỗ trợ'])->assertStatus(201)
            ->assertJsonPath('conversation.recipient.name', 'Hỗ trợ hệ thống');
        $this->getJson('/api/chat/support')->assertJsonPath('data.conversation.status', 'accepted')->assertDontSee('Tên Thật');
        $this->getJson('/api/chat/conversations')->assertOk()->assertJsonCount(1, 'data')->assertDontSee('Tên Thật');

        // Quản trị viên nhận thẳng vào hộp thư và thấy tên người gửi.
        $this->actingAs($admin)->getJson('/api/chat/conversations?tab=main')->assertOk()
            ->assertJsonPath('data.0.recipient.name', $reader->name)->assertJsonPath('data.0.unread_count', 1);
        $this->getJson('/api/chat/support')->assertOk()->assertJsonPath('data', null);
    }

    public function test_support_is_always_open_even_for_broken_or_pending_old_conversations(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        foreach (['reader', 'creator'] as $role) {
            $user = User::factory()->create(['role' => $role, 'is_active' => true]);
            $conversation = Conversation::create([
                'type' => 'direct', 'status' => 'pending', 'initiator_id' => $admin->id,
                'user_one_id' => $admin->id, 'user_two_id' => $user->id,
            ]);
            $conversation->participants()->create(['user_id' => $admin->id]);

            $this->actingAs($user)->getJson('/api/chat/support')->assertOk()
                ->assertJsonPath('data.conversation.id', $conversation->id)
                ->assertJsonPath('data.conversation.is_pending_request', false);
            $this->getJson("/api/chat/conversations/{$conversation->id}")->assertOk();
            $this->getJson("/api/chat/conversations/{$conversation->id}/messages")->assertOk();
            $this->postJson("/api/chat/conversations/{$conversation->id}/messages", ['body' => 'chào'])->assertStatus(201);
        }
    }

    public function test_an_old_rejected_request_reopens_for_support_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $reader = User::factory()->create(['role' => 'reader', 'is_active' => true]);
        $this->actingAs($reader)->postJson("/api/chat/direct/{$admin->id}/messages", ['body' => 'Lần 1'])->assertStatus(201);
        $conversation = Conversation::firstOrFail();
        $conversation->update(['status' => 'rejected']);

        $this->postJson("/api/chat/conversations/{$conversation->id}/messages", ['body' => 'Lần 2'])->assertStatus(201);
        $this->assertSame('accepted', $conversation->fresh()->status);
    }
}
