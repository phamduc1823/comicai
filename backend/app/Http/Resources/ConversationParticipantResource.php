<?php

namespace App\Http\Resources;

use App\Services\SupportContactService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConversationParticipantResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     * Never exposes password, email, or internal authentication data.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'conversation_id' => (int) $this->conversation_id,
            'user_id' => (int) $this->user_id,
            'user' => $this->whenLoaded('user', fn () => SupportContactService::summary($this->user, $request->user())),
            'last_read_message_id' => $this->last_read_message_id !== null ? (int) $this->last_read_message_id : null,
            'last_read_at' => $this->last_read_at?->toISOString(),
            // Private to its owner: the other side must not learn that they were muted
            'is_muted' => $this->when((int) $this->user_id === (int) $request->user()?->id, fn () => (bool) $this->is_muted),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
