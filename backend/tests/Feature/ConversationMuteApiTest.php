<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ConversationMuteApiTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    private User $creator;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = User::factory()->create();
        $this->creator = User::factory()->create();
        $this->conversation = $this->conversationWithUnread($this->creator, 2);
    }

    public function test_muted_conversation_is_left_out_of_the_total_but_keeps_its_own_count(): void
    {
        $this->conversationWithUnread(User::factory()->create(), 3);
        $this->assertSame(5, $this->unread()['total_unread']);

        $this->mute(true)->assertOk()->assertJsonPath('data.is_muted', true);

        $unread = $this->unread();
        $this->assertSame(3, $unread['total_unread']);
        $this->assertSame(2, collect($unread['conversations'])->firstWhere('conversation_id', $this->conversation->id)['unread_count']);

        $this->mute(false)->assertOk()->assertJsonPath('data.is_muted', false);
        $this->assertSame(5, $this->unread()['total_unread']);
    }

    public function test_message_requests_are_left_out_of_the_total_until_accepted(): void
    {
        $sender = User::factory()->create();
        $request = $this->conversationWithUnread($sender, 4);
        $request->update(['status' => 'pending', 'initiator_id' => $sender->id]);

        $unread = $this->unread();
        $this->assertSame(2, $unread['total_unread']);
        $this->assertSame(4, collect($unread['conversations'])->firstWhere('conversation_id', $request->id)['unread_count']);

        $this->postJson("/api/chat/conversations/{$request->id}/accept")->assertOk();
        $this->assertSame(6, $this->unread()['total_unread']);
    }

    public function test_muting_only_affects_the_owner_and_is_hidden_from_the_other_side(): void
    {
        $this->mute(true)->assertOk();
        $url = "/api/chat/conversations/{$this->conversation->id}";

        $this->actingAs($this->reader, 'sanctum')->getJson($url)->assertJsonPath('data.is_muted', true);

        $seenByCreator = $this->actingAs($this->creator, 'sanctum')->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.is_muted', false)
            ->json('data.participants');
        $this->assertArrayNotHasKey('is_muted', collect($seenByCreator)->firstWhere('user_id', $this->reader->id));

        $list = $this->actingAs($this->reader, 'sanctum')->getJson('/api/chat/conversations')->json('data');
        $this->assertTrue($list[0]['is_muted']);
        $this->assertSame(2, $list[0]['unread_count']);
    }

    public function test_messages_are_still_delivered_and_marked_as_muted_for_the_recipient_only(): void
    {
        $this->mute(true)->assertOk();
        Event::fake([ConversationUpdated::class]);
        $url = "/api/chat/conversations/{$this->conversation->id}/messages";

        $this->actingAs($this->creator, 'sanctum')->postJson($url, ['body' => 'Chương mới đã lên'])->assertCreated();
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->recipientId === $this->reader->id
            && $e->broadcastWith()['is_muted'] === true && $e->broadcastWith()['unread_count'] === 3);

        $this->actingAs($this->reader, 'sanctum')->postJson($url, ['body' => 'Cảm ơn'])->assertCreated();
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->recipientId === $this->creator->id
            && $e->broadcastWith()['is_muted'] === false);
    }

    public function test_only_participants_can_mute_and_input_is_validated(): void
    {
        $url = "/api/chat/conversations/{$this->conversation->id}/mute";
        $this->putJson($url, ['is_muted' => true])->assertUnauthorized();

        $this->actingAs(User::factory()->create(), 'sanctum')->putJson($url, ['is_muted' => true])->assertNotFound();

        $this->actingAs($this->reader, 'sanctum');
        $this->putJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('is_muted');
        $this->putJson($url, ['is_muted' => 'abc'])->assertUnprocessable();
        $this->putJson($url, ['is_muted' => true, 'user_id' => $this->creator->id])->assertUnprocessable();
        $this->assertDatabaseMissing('conversation_participants', ['is_muted' => true]);
    }

    private function conversationWithUnread(User $sender, int $count): Conversation
    {
        $conversation = Conversation::factory()->betweenUsers($this->reader->id, $sender->id)->withParticipants()
            ->create(['last_message_at' => now()]);
        Message::factory()->count($count)->forConversationAndSender($conversation, $sender)->create();

        return $conversation;
    }

    private function mute(bool $isMuted)
    {
        return $this->actingAs($this->reader, 'sanctum')
            ->putJson("/api/chat/conversations/{$this->conversation->id}/mute", ['is_muted' => $isMuted]);
    }

    /** @return array{total_unread: int, conversations: list<array{conversation_id: int, unread_count: int}>} */
    private function unread(): array
    {
        return $this->actingAs($this->reader, 'sanctum')->getJson('/api/chat/unread-count')->json('data');
    }
}
