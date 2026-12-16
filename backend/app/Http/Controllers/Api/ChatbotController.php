<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SendChatbotMessageRequest;
use App\Services\Chatbot\ChatbotMessageService;
use App\Services\Chatbot\SystemAssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Every action is scoped to the authenticated session user; no user id is read from input.
 */
class ChatbotController extends Controller
{
    public function __construct(
        protected ChatbotMessageService $chat,
        protected SystemAssistantService $assistant
    ) {}

    public function bootstrap(Request $request): JsonResponse
    {
        return $this->notInstalled() ?? $this->success($this->chat->status($request->user()));
    }

    public function systemAssistant(Request $request): JsonResponse
    {
        return $this->success(['groups' => $this->assistant->menu($request->user())]);
    }

    public function query(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question_id' => ['required', 'string', Rule::in($this->assistant->questionIds($request->user()))],
        ]);

        return $this->success($this->assistant->answer($validated['question_id']));
    }

    public function conversation(Request $request): JsonResponse
    {
        return $this->notInstalled() ?? $this->success(['messages' => $this->chat->history($request->user())]);
    }

    public function message(SendChatbotMessageRequest $request): JsonResponse
    {
        if ($response = $this->notInstalled()) {
            return $response;
        }

        [$status, $body] = $this->chat->send(
            $request->user(),
            (string) $request->validated('message'),
            (string) $request->validated('client_request_id')
        );

        return response()->json($body, $status);
    }

    public function destroyConversation(Request $request): JsonResponse
    {
        if ($response = $this->notInstalled()) {
            return $response;
        }

        $this->chat->clear($request->user());

        return $this->success(['messages' => []]);
    }

    /**
     * The AI tab needs its own tables. Say so clearly when the migration has not been run,
     * instead of letting the first query surface as a generic system error.
     */
    private function notInstalled(): ?JsonResponse
    {
        if (Schema::hasTable('chatbot_requests') && Schema::hasTable('chatbot_messages')) {
            return null;
        }

        Log::warning('Chatbot tables are missing; run migration 2026_12_16_000001_create_chatbot_tables.');

        return response()->json([
            'status' => 'error',
            'error_code' => 'CHAT_NOT_INSTALLED',
            'message' => 'Chat với AI chưa được cài đặt trên máy chủ. Vui lòng liên hệ Admin. Trợ lý BlueToon vẫn dùng được.',
        ], 503);
    }

    private function success(array $data): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $data]);
    }
}
