<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\GeneratePostDraftRequest;
use App\Models\Post;
use App\Services\PostAssistant\PostAssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * AI post drafts (CAI-AI-POST-P1). Scoped to the session user; nothing is ever posted here.
 */
class PostAssistantController extends Controller
{
    public function __construct(protected PostAssistantService $assistant) {}

    public function status(Request $request): JsonResponse
    {
        Gate::authorize('create', Post::class);

        return $this->notInstalled()
            ?? response()->json(['status' => 'success', 'data' => $this->assistant->status($request->user())]);
    }

    public function generate(GeneratePostDraftRequest $request): JsonResponse
    {
        if ($response = $this->notInstalled()) {
            return $response;
        }

        [$status, $body] = $this->assistant->generate($request->user(), $request->validated());

        return response()->json($body, $status);
    }

    private function notInstalled(): ?JsonResponse
    {
        if (Schema::hasTable('ai_post_requests')) {
            return null;
        }

        Log::warning('ai_post_requests is missing; run migration 2026_12_16_000002_create_ai_post_requests_table.');

        return response()->json([
            'status' => 'error',
            'error_code' => 'AI_POST_NOT_INSTALLED',
            'message' => 'Trợ lý viết bài chưa được cài đặt trên máy chủ. Vui lòng liên hệ Admin.',
        ], 503);
    }
}
