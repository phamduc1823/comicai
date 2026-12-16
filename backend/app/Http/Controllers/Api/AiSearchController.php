<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequestIdMiddleware;
use App\Http\Requests\AiSearchRequest;
use App\Services\AI\AiProviderManager;
use App\Services\AI\AiQuotaManager;
use App\Services\AI\AiRequestCoordinator;
use App\Services\AI\AiUsageTracker;
use App\Services\Contracts\AiSearchServiceInterface;
use App\Services\GeminiQueryUnderstandingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiSearchController extends Controller
{
    public function __construct(
        protected AiSearchServiceInterface $searchService,
        protected GeminiQueryUnderstandingService $geminiService,
        protected AiProviderManager $providerManager,
        protected AiQuotaManager $quotaManager,
        protected AiUsageTracker $usageTracker,
        protected ?AiRequestCoordinator $coordinator = null
    ) {}

    /**
     * Search comics using semantic search, Gemini query understanding, or safe keyword/tag fallback.
     */
    public function search(AiSearchRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $query = (string) $validated['q'];
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 15;
        $mode = (string) ($validated['mode'] ?? 'normal');

        $filters = array_filter([
            'genre' => $validated['genre'] ?? null,
            'tag' => $validated['tag'] ?? null,
            'age_rating' => $validated['age_rating'] ?? null,
            'status' => $validated['status'] ?? null,
            'page' => $validated['page'] ?? null,
        ], fn ($val) => ! is_null($val) && $val !== '' && $val !== []);

        $results = [];
        $isFallback = false;
        $aiUsed = false;
        $fallbackNotice = null;
        $requestId = $this->resolveCorrelationRequestId($request);
        $remainingFreeToday = null;
        $quotaExhausted = false;
        $insufficientCoins = false;
        $requiredCoins = null;

        if ($mode === 'ai') {
            $user = $request->user() ?? $request->user('sanctum');
            $rawIdem = $request->header('X-Idempotency-Key');
            $idempotencyKey = is_string($rawIdem) ? substr(trim($rawIdem), 0, 64) : null;
            $coordinator = $this->coordinator ?? app(AiRequestCoordinator::class);

            $execution = $coordinator->execute(
                feature: 'search',
                modelRole: 'default_text',
                user: $user,
                ipAddress: $request->ip(),
                executor: function (array $ctx) use ($query): array {
                    $outcome = $this->geminiService->understandDetailed($query, $ctx['telemetry_context']);

                    return [
                        'ok' => $outcome['status'] === 'ok' && $outcome['clues'] !== null,
                        'data' => $outcome,
                        'error_code' => $outcome['error_code'],
                    ];
                },
                requestId: $requestId,
                idempotencyKey: $idempotencyKey
            );

            $requestId = $execution['request_id'];
            $remainingFreeToday = $execution['remaining_free_today'];
            $quotaExhausted = $execution['quota_exhausted'];
            $insufficientCoins = $execution['insufficient_coins'];
            $requiredCoins = $execution['required_coins'];

            if (! $execution['ok']) {
                $results = $this->searchService->getFallbackService()->search($query, $filters, $limit);
                $aiUsed = false;
                $isFallback = true;
                $fallbackNotice = match ($execution['reason']) {
                    'AI_FREE_QUOTA_EXHAUSTED', 'AI_INSUFFICIENT_COINS', 'MOCK_BILLING_RESERVE_FAILED' => 'Bạn đã hết lượt tìm kiếm AI miễn phí hôm nay; đã tự động chuyển sang tìm kiếm từ khóa thông thường.',
                    'AI_REPLAY_BLOCKED' => 'Yêu cầu tìm kiếm AI trùng lặp đã được chuyển sang tìm kiếm từ khóa thông thường để bảo vệ hạn mức.',
                    'AI_USER_RPM_EXCEEDED', 'AI_GLOBAL_RPM_EXCEEDED', 'AI_GLOBAL_DAILY_CAP_EXCEEDED', 'AI_CIRCUIT_OPEN' => 'Dịch vụ AI đang quá tải hoặc tạm giới hạn; đã tự động chuyển sang tìm kiếm từ khóa thông thường.',
                    'AI_DISABLED', 'AI_MODEL_BLOCKED' => 'Dịch vụ tìm kiếm AI hiện đang tắt hoặc chưa sẵn sàng; đã tự động chuyển sang tìm kiếm từ khóa thông thường.',
                    default => 'Dịch vụ AI phân tích truy vấn tạm thời gián đoạn hoặc quá thời gian chờ; đã tự động chuyển sang tìm kiếm từ khóa thông thường.',
                };
            } else {
                $outcome = $execution['data'];
                $actorContext = [
                    'user_id' => $user?->id,
                    'actor_type' => $user ? (string) $user->role : 'guest',
                    'actor_key_hash' => $this->quotaManager->buildActorKeyHash($user, $request->ip()),
                ];

                try {
                    $results = $this->usageTracker->runWithRequestId(
                        $requestId,
                        fn () => $this->searchService->searchWithClues($outcome['clues'], $filters, $limit, $query),
                        $actorContext
                    );
                    $isFallback = ! empty($results) && ! empty($results[0]['is_fallback']);
                    $aiUsed = ! $isFallback;
                    $fallbackNotice = $isFallback
                        ? 'Dịch vụ AI phân tích ngữ nghĩa không khả dụng; đã tự động tìm kiếm theo manh mối cấu trúc an toàn.'
                        : null;
                } catch (Throwable $postError) {
                    Log::warning('Post-Gemini search processing failed after quota commit', [
                        'error_type' => get_class($postError),
                        'request_id' => $requestId,
                    ]);
                    $results = $this->searchService->getFallbackService()->search($query, $filters, $limit);
                    $aiUsed = false;
                    $isFallback = true;
                    $fallbackNotice = 'Đã chuyển sang tìm kiếm từ khóa thông thường do gián đoạn xử lý dữ liệu.';
                }
            }
        } else {
            // Mode is normal: deterministic database search without invoking external AI APIs
            $results = $this->searchService->getFallbackService()->search($query, $filters, $limit);
            $aiUsed = false;
            $isFallback = true;
        }

        return response()->json([
            'data' => $results,
            'meta' => [
                'total' => count($results),
                'query' => $query,
                'limit' => $limit,
                'mode' => $mode,
                'is_fallback' => $isFallback,
                'ai_used' => $aiUsed,
                'fallback_notice' => $fallbackNotice,
                'request_id' => $requestId,
                'remaining_free_today' => $remainingFreeToday,
                'quota_exhausted' => $quotaExhausted,
                'insufficient_coins' => $insufficientCoins,
                'required_coins' => $requiredCoins,
            ],
        ])->header(RequestIdMiddleware::HEADER_NAME, $requestId);
    }

    protected function resolveCorrelationRequestId(AiSearchRequest $request): string
    {
        $attr = $request->attributes->get(RequestIdMiddleware::ATTRIBUTE_KEY);
        if (is_string($attr) && $this->usageTracker->isValidRequestId($attr) && trim($attr) !== '') {
            return trim($attr);
        }

        $header = $request->header(RequestIdMiddleware::HEADER_NAME);
        if (is_string($header) && $this->usageTracker->isValidRequestId($header) && trim($header) !== '') {
            return trim($header);
        }

        return $this->usageTracker->resolveRequestId(null);
    }
}
