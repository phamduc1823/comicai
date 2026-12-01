<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConversationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currentUserId = $request->user()?->id;

        // In direct conversation, find the recipient (the other participant)
        $recipient = null;
        if ($this->type === 'direct') {
            $otherUser = null;
            if ($this->relationLoaded('users')) {
                $otherUser = $this->users->firstWhere('id', '!=', $currentUserId);
            } elseif ($this->relationLoaded('participants')) {
                $otherUser = $this->participants->firstWhere('user_id', '!=', $currentUserId)?->user;
            }

            if ($otherUser) {
                $avatarUrl = null;
                if ($otherUser->avatar_path) {
                    if (str_starts_with($otherUser->avatar_path, 'http')) {
                        $avatarUrl = $otherUser->avatar_path;
                    } else {
                        $avatarUrl = \Illuminate\Support\Facades\Storage::disk('public')->url($otherUser->avatar_path);
                    }
                }

                $recipient = [
                    'id' => $otherUser->id,
                    'name' => $otherUser->name,
                    'avatar_path' => $otherUser->avatar_path,
                    'avatar_url' => $avatarUrl,
                    'role' => $otherUser->role,
                ];
            }
        }

        return [
            'id' => (int) $this->id,
            'type' => $this->type,
            'recipient' => $recipient,
            'last_message' => $this->whenLoaded('lastMessage', function () {
                if (! $this->lastMessage) {
                    return null;
                }
                return [
                    'id' => (int) $this->lastMessage->id,
                    'sender_id' => (int) $this->lastMessage->sender_id,
                    'type' => (string) $this->lastMessage->type,
                    'body' => (string) $this->lastMessage->body,
                    'created_at' => $this->lastMessage->created_at?->toISOString(),
                ];
            }),
            'last_message_at' => $this->last_message_at?->toISOString(),
            'participants' => ConversationParticipantResource::collection($this->whenLoaded('participants')),
            'status' => $this->status ?? 'accepted',
            'initiator_id' => $this->initiator_id ? (int) $this->initiator_id : null,
            'is_pending_request' => $currentUserId && method_exists($this->resource, 'isPendingRequestFor')
                ? $this->resource->isPendingRequestFor($currentUserId)
                : false,
            'unread_count' => (int) ($this->unread_count ?? 0),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
