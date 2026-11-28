<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreErrorFeedbackRequest;
use App\Models\ErrorFeedback;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class ErrorFeedbackController extends Controller
{
    /**
     * Store a new error feedback report.
     * Publicly accessible by both guests and authenticated users.
     */
    public function store(StoreErrorFeedbackRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user('sanctum');

        $feedback = ErrorFeedback::create([
            'user_id' => $user?->id,
            'error_code' => $validated['error_code'],
            'error_reference' => $validated['error_reference'] ?? null,
            'url' => $validated['url'],
            'description' => $validated['description'],
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);

        Log::info('System Error Feedback received', [
            'id' => $feedback->id,
            'error_code' => $feedback->error_code,
            'error_reference' => $feedback->error_reference,
            'url' => $feedback->url,
            'user_id' => $feedback->user_id,
        ]);

        // Dispatch real-time notification to all active administrators
        try {
            app(NotificationService::class)->notifyErrorFeedbackSubmitted($feedback);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cảm ơn bạn! Phản hồi lỗi đã được gửi thành công.',
            'data' => [
                'id' => $feedback->id,
                'created_at' => $feedback->created_at?->toISOString(),
            ],
        ], 201);
    }
}
