<?php

namespace App\Services\PostAssistant;

use App\Exceptions\InsufficientCoinsException;
use App\Models\AiPostRequest;
use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\User;
use App\Services\AI\AiFeatureSettings;
use App\Services\AI\AiProviderManager;
use App\Services\AI\AiQuotaManager;
use App\Services\AI\Contracts\AiCoinBillingServiceInterface;
use App\Services\AI\DTO\AiRequestOptions;
use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\Exceptions\AiProviderReasonException;
use App\Services\AI\PromptManager;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Community post drafts (CAI-AI-POST-P1): reserve (free slot or Coin debit) → call provider →
 * commit, or release/refund. No transaction is held while the provider is being called.
 * This service never creates or edits a post.
 */
class PostAssistantService
{
    public const FEATURE = 'post_generator';

    /**
     * Block / finish reasons the Gemini API documents as a safety or prohibited-content refusal.
     * OTHER ("unknown"), RECITATION and SPII ("potentially contains") do not establish a violation.
     */
    private const VIOLATION_REASONS = ['SAFETY', 'BLOCKLIST', 'PROHIBITED_CONTENT'];

    public function __construct(
        protected PostContentGuard $guard,
        protected AiProviderManager $providerManager,
        protected AiQuotaManager $quotaManager,
        protected AiCoinBillingServiceInterface $billing,
        protected WalletServiceInterface $wallet,
        protected PromptManager $promptManager,
        protected AiFeatureSettings $settings
    ) {}

    public function isAvailable(): bool
    {
        return $this->providerManager->isFeatureEnabled(self::FEATURE) && $this->providerManager->isProviderReady();
    }

    /** @return array<string, mixed> */
    public function status(User $user): array
    {
        $this->releaseStale($user->id);
        $this->purge();
        $used = $this->settings->scopeUsedFree(AiPostRequest::query(), self::FEATURE, $user->id, $this->today());
        $freeLimit = $this->settings->freeLimit(self::FEATURE);
        $freeRemaining = max(0, $freeLimit - (clone $used)->count());
        $labels = fn (string $key) => collect((array) config("ai.post_generator.{$key}"))
            ->map(fn (array $item, string $value) => ['value' => $value, 'label' => $item['label']])
            ->values()->all();

        return [
            'ai_available' => $this->isAvailable(),
            'free_limit' => $freeLimit,
            'free_remaining' => $freeRemaining,
            'free_reset_hours' => $this->settings->freeResetHours(self::FEATURE),
            'price' => (int) $this->billing->getApprovedPrice(self::FEATURE),
            'balance' => $this->wallet->getBalance($user),
            'next_reset_at' => $this->settings->nextFreeAt($used, self::FEATURE, $this->quotaManager->getNextQuotaResetIso()),
            'max_topic_length' => (int) config('ai.post_generator.max_topic_length', 500),
            'styles' => $labels('styles'),
            'lengths' => $labels('lengths'),
        ];
    }

    /**
     * @param array{mode:string,topic:string,style:string,length?:?string,comic_id?:?int,client_request_id:string} $input
     * @return array{0:int,1:array<string,mixed>} HTTP status and response body
     */
    public function generate(User $user, array $input): array
    {
        $lock = Cache::lock("post_assistant:inflight:{$user->id}", (int) config('ai.post_generator.stale_after_seconds', 180));
        if (! $lock->get()) {
            return $this->error($user, 409, 'REQUEST_IN_PROGRESS', 'Yêu cầu trước đang được xử lý. Vui lòng đợi trong giây lát.');
        }

        try {
            // A client that disconnects must not leave a debit without a commit or refund.
            ignore_user_abort(true);

            return $this->process($user, $input);
        } finally {
            $lock->release();
        }
    }

    private function process(User $user, array $input): array
    {
        $this->releaseStale($user->id);
        $this->purge();

        $mode = $input['mode'];
        $length = $mode === 'write' ? $input['length'] : null;
        $comicId = isset($input['comic_id']) ? (int) $input['comic_id'] : null;
        $hash = hash('sha256', json_encode([$mode, $input['topic'], $input['style'], $length, $comicId]));

        $existing = AiPostRequest::where('user_id', $user->id)->where('client_request_id', $input['client_request_id'])->first();
        if ($existing) {
            if (! hash_equals($existing->payload_hash, $hash)) {
                return $this->error($user, 422, 'IDEMPOTENCY_MISMATCH', 'Mã yêu cầu đã được dùng cho một yêu cầu khác.');
            }
            if ($existing->status === AiPostRequest::COMPLETED) {
                return $this->replay($user, $existing);
            }
            if ($existing->status === AiPostRequest::PROCESSING) {
                return $this->error($user, 409, 'REQUEST_IN_PROGRESS', 'Yêu cầu này đang được xử lý.');
            }
        }

        if (! $this->isAvailable()) {
            return $this->unavailable($user);
        }

        $topic = $this->guard->redact($input['topic']);
        if ($this->guard->isBlocked($topic)) {
            return $this->error($user, 422, PostOutcome::BLOCKED_PRE_PROVIDER, 'Chủ đề này vi phạm quy định của nền tảng nên không được xử lý. Bạn không bị tính lượt.');
        }

        $offTopicKey = "post_assistant:off_topic:{$user->id}:{$this->today()}";
        if ((int) Cache::get($offTopicKey, 0) >= (int) config('ai.post_generator.max_unbilled_per_day', 10)) {
            return $this->error($user, 429, 'DAILY_LIMIT', 'Hôm nay bạn đã gửi quá nhiều chủ đề ngoài phạm vi. Vui lòng quay lại vào ngày mai.');
        }
        // With a comic selected the post is about that comic, whatever words the topic uses.
        if ($comicId === null && $this->guard->isOffTopic($topic)) {
            $this->countOffTopic($offTopicKey);

            return $this->failure($user, PostOutcome::OFF_TOPIC);
        }

        $comic = null;
        if ($comicId !== null) {
            $comic = $this->comicMetadata($comicId);
            if ($comic === null) {
                return $this->error($user, 422, 'COMIC_NOT_FOUND', 'Không tìm thấy truyện đã được duyệt. Bạn không bị tính lượt.');
            }
        }

        $models = $this->allowedModels();
        if ($models === []) {
            return $this->unavailable($user);
        }

        // Reserve provider quota before any Coin, so "everything busy" never charges.
        $slot = $this->nextModel($models);
        if ($slot === null) {
            return $this->error($user, 503, 'AI_BUSY', 'Dịch vụ AI đang quá tải. Vui lòng thử lại sau. Bạn không bị trừ Coin.');
        }

        try {
            $request = $this->reserve($user, $input['client_request_id'], $hash, $mode, $existing);
        } catch (InsufficientCoinsException) {
            $this->quotaManager->release($slot['reservation_id']);

            return $this->error($user, 402, 'INSUFFICIENT_COINS', 'Số dư Coin không đủ. Vui lòng nạp thêm Coin để tiếp tục.');
        } catch (Throwable $e) {
            $this->quotaManager->release($slot['reservation_id']);
            throw $e;
        }

        $variables = ['mode' => $mode, 'topic' => $topic, 'style' => $input['style'], 'length' => $length, 'comic' => $comic];
        [$outcome, $result] = $this->askWithFallback($user, $request, $slot, $models, $variables);

        if (! in_array($outcome, [PostOutcome::SUCCESS, PostOutcome::SAFETY_REFUSAL], true)) {
            $this->release($request, $outcome);
            if ($outcome === PostOutcome::OFF_TOPIC) {
                $this->countOffTopic($offTopicKey);
            }

            return $this->failure($user, $outcome);
        }

        try {
            $this->commit($request, $outcome, $result);
        } catch (Throwable $e) {
            $this->release($request, 'SAVE_FAILED');
            throw $e;
        }

        return $outcome === PostOutcome::SUCCESS
            ? $this->success($user, $request, $result, $request->coin_cost, $request->charge_type === AiPostRequest::FREE)
            : $this->refusal($user, $request->coin_cost, $request->charge_type === AiPostRequest::FREE);
    }

    private function countOffTopic(string $key): void
    {
        Cache::add($key, 0, $this->quotaManager->quotaEndOfDay());
        Cache::increment($key);
    }

    /** Only public fields of an approved comic. Never chapters or images. */
    private function comicMetadata(int $comicId): ?array
    {
        $comic = Comic::query()
            ->select(['id', 'title', 'description', 'author_name'])
            ->with(['genres:id,name', 'tags:id,name'])
            ->where('approval_status', 'approved')
            ->find($comicId);

        return $comic ? [
            'title' => (string) $comic->title,
            'description' => mb_substr((string) $comic->description, 0, 700),
            'author' => (string) $comic->author_name,
            'genres' => $comic->genres->pluck('name')->all(),
            'hashtags' => $comic->tags->pluck('name')->take(15)->all(),
        ] : null;
    }

    /** @return array<int, string> the configured chain minus models the platform does not allow */
    private function allowedModels(): array
    {
        return array_values(array_filter((array) config('ai.post_generator.models', []), function ($model) {
            try {
                $this->providerManager->assertModelAllowed((string) $model, 'generateContent');

                return true;
            } catch (Throwable) {
                return false;
            }
        }));
    }

    /**
     * @param array<int, string> $queue
     * @return array{model:string,reservation_id:?string}|null
     */
    private function nextModel(array &$queue): ?array
    {
        while (($model = array_shift($queue)) !== null) {
            $quota = $this->quotaManager->reserveGlobalModelQuota($model);
            if ($quota['allowed']) {
                return ['model' => $model, 'reservation_id' => $quota['reservation_id']];
            }
        }

        return null;
    }

    /**
     * Try each model until one gives a usable answer. The user is charged once, whatever the count.
     *
     * @return array{0:string,1:array<string,mixed>|null} outcome code and result
     */
    private function askWithFallback(User $user, AiPostRequest $request, array $slot, array $queue, array $variables): array
    {
        $deadline = microtime(true) + (int) config('ai.post_generator.fallback_budget_seconds', 25);
        $outcome = PostOutcome::UNAVAILABLE;

        while ($slot !== null) {
            $timeout = (int) max(1, min((int) config('ai.post_generator.timeout', 15), ceil($deadline - microtime(true))));
            $started = microtime(true);

            try {
                [$outcome, $result] = $this->ask($user, $request, $slot['model'], $variables, $timeout);
                $this->quotaManager->commit($slot['reservation_id']);
                if ($outcome !== PostOutcome::INVALID_RESPONSE) {
                    return [$outcome, $result];
                }
            } catch (Throwable $e) {
                $outcome = $this->classify($e, microtime(true) - $started >= $timeout - 0.5);
                // A refusal means the provider did the work, so its quota stays consumed.
                $outcome === PostOutcome::SAFETY_REFUSAL
                    ? $this->quotaManager->commit($slot['reservation_id'])
                    : $this->quotaManager->release($slot['reservation_id']);
                // Never log the topic or the exception message.
                Log::warning('Post assistant provider call failed', [
                    'ai_post_request_id' => $request->id,
                    'model' => $slot['model'],
                    'error' => $e instanceof AiProviderException ? $e->errorCode : get_class($e),
                ]);

                // Another model would answer the same way to a refusal or a bad key.
                if (in_array($outcome, [PostOutcome::SAFETY_REFUSAL, PostOutcome::AUTH_ERROR], true)) {
                    return [$outcome, null];
                }
            }

            $slot = $deadline - microtime(true) >= 2 ? $this->nextModel($queue) : null;
        }

        return [$outcome, null];
    }

    private function classify(Throwable $e, bool $timedOut): string
    {
        if (! $e instanceof AiProviderException) {
            return PostOutcome::UNAVAILABLE;
        }

        $reason = $e instanceof AiProviderReasonException ? $e->providerReason : '';

        return match (true) {
            // A block with no clear violation reason (OTHER, RECITATION, …) is not charged.
            $e->errorCode === 'AI_SAFETY_BLOCKED' => in_array($reason, self::VIOLATION_REASONS, true)
                ? PostOutcome::SAFETY_REFUSAL
                : PostOutcome::INVALID_RESPONSE,
            $e->errorCode === 'AI_KEY_MISSING', in_array($e->httpStatus, [401, 403], true), $reason === 'API_KEY_INVALID' => PostOutcome::AUTH_ERROR,
            in_array($e->errorCode, ['AI_EMPTY_CANDIDATES', 'AI_MAX_TOKENS_TRUNCATED'], true) => PostOutcome::INVALID_RESPONSE,
            $e->errorCode === 'AI_CONNECTION_ERROR' && $timedOut => PostOutcome::TIMEOUT,
            default => PostOutcome::UNAVAILABLE,
        };
    }

    /** @return array{0:string,1:array<string,mixed>|null} */
    private function ask(User $user, AiPostRequest $request, string $model, array $variables, int $timeout): array
    {
        $prompt = $this->promptManager->build('post_writer', $variables);

        $response = $this->providerManager->client()->generateContent(new AiRequestOptions(
            taskType: $prompt['task'],
            model: $model,
            parts: [['text' => $prompt['user_text']]],
            systemInstruction: $prompt['system_instruction'],
            promptVersion: $prompt['version'],
            maxOutputTokens: $prompt['max_output_tokens'],
            responseMimeType: $prompt['response_mime_type'],
            responseSchema: $prompt['response_schema'],
            thinkingLevel: $prompt['thinking_level'],
            timeoutSeconds: $timeout,
            telemetryContext: [
                'user_id' => $user->id,
                'actor_type' => (string) $user->role,
                'actor_key_hash' => $this->quotaManager->buildActorKeyHash($user, null),
                'reference_type' => 'ai_post_request',
                'reference_id' => $request->id,
                'coin_transaction_id' => $request->debit_transaction_id,
            ],
        ));

        // LANGUAGE, OTHER, MAX_TOKENS, … : the answer was cut off or flagged, so it is not delivered.
        if ($response->finishReason !== null && $response->finishReason !== 'STOP') {
            return [PostOutcome::INVALID_RESPONSE, null];
        }

        $status = $response->json['status'] ?? null;
        if ($status === 'policy_violation') {
            return [PostOutcome::SAFETY_REFUSAL, null];
        }
        if ($status === 'off_topic') {
            return [PostOutcome::OFF_TOPIC, null];
        }
        if ($status !== 'ok') {
            return [PostOutcome::INVALID_RESPONSE, null];
        }

        if ($variables['mode'] === 'ideas') {
            $ideas = $this->guard->ideas($response->json['ideas'] ?? null);

            return $ideas === null ? [PostOutcome::INVALID_RESPONSE, null] : [PostOutcome::SUCCESS, ['ideas' => $ideas]];
        }

        $length = config("ai.post_generator.lengths.{$variables['length']}");
        $content = $this->guard->content($response->json['content'] ?? null, $length);

        return $content === null ? [PostOutcome::INVALID_RESPONSE, null] : [PostOutcome::SUCCESS, ['content' => $content]];
    }

    /** Take today's free slot, otherwise debit Coin. Row and debit are written atomically. */
    private function reserve(User $user, string $clientRequestId, string $hash, string $mode, ?AiPostRequest $retry): AiPostRequest
    {
        // Creates the wallet (and welcome bonus) outside the billing transaction.
        $this->wallet->getOrCreateWallet($user);
        $attributes = [
            'payload_hash' => $hash,
            'mode' => $mode,
            'quota_date' => $this->today(),
            'status' => AiPostRequest::PROCESSING,
            'outcome' => null,
            'attempt' => $retry ? $retry->attempt + 1 : 1,
            'debit_transaction_id' => null,
            'refund_transaction_id' => null,
        ];
        $write = function (array $extra) use ($user, $clientRequestId, $retry, $attributes): AiPostRequest {
            $request = $retry
                ? AiPostRequest::findOrFail($retry->id)
                : new AiPostRequest(['user_id' => $user->id, 'client_request_id' => $clientRequestId]);
            $request->forceFill($attributes + $extra)->save();

            return $request;
        };

        // A retried row starts a new free window from now.
        $attributes['created_at'] = now();
        $today = $this->today();
        $used = $this->settings->scopeUsedFree(AiPostRequest::query(), self::FEATURE, $user->id, $today)->count();

        if ($used < $this->settings->freeLimit(self::FEATURE)) {
            $slot = 1 + (int) AiPostRequest::where('user_id', $user->id)->where('quota_date', $today)->max('free_slot');
            try {
                return DB::transaction(fn () => $write(['free_slot' => $slot, 'charge_type' => AiPostRequest::FREE, 'coin_cost' => 0]));
            } catch (UniqueConstraintViolationException) {
                // Another request took this free turn: fall through to the paid path.
            }
        }

        return DB::transaction(function () use ($user, $write) {
            $price = (int) $this->billing->getApprovedPrice(self::FEATURE);
            $request = $write(['free_slot' => null, 'charge_type' => AiPostRequest::PAID, 'coin_cost' => $price]);

            $debit = $this->billing->charge($user, self::FEATURE, "post_{$request->id}_{$request->attempt}", [
                'reference_type' => 'ai_post_request',
                'reference_id' => $request->id,
                'attempt' => $request->attempt,
            ]);
            $request->update(['debit_transaction_id' => $debit['transaction_id']]);

            return $request;
        });
    }

    private function commit(AiPostRequest $request, string $outcome, ?array $result): void
    {
        DB::transaction(function () use ($request, $outcome, $result) {
            $locked = AiPostRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== AiPostRequest::PROCESSING) {
                throw new RuntimeException('Post assistant request was already settled.');
            }

            $locked->update([
                'status' => AiPostRequest::COMPLETED,
                'outcome' => $outcome,
                'result' => $result,
                'result_expires_at' => $result === null ? null : now()->addMinutes((int) config('ai.post_generator.result_ttl_minutes', 60)),
            ]);
        });
    }

    /** Give back the free slot or refund the Coin, exactly once. */
    private function release(AiPostRequest $request, string $outcome): void
    {
        DB::transaction(function () use ($request, $outcome) {
            $locked = AiPostRequest::whereKey($request->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== AiPostRequest::PROCESSING) {
                return;
            }

            $refundId = null;
            if ($locked->debit_transaction_id) {
                $user = User::findOrFail($locked->user_id);
                $debit = CoinTransaction::findOrFail($locked->debit_transaction_id);
                $refundId = $this->billing->refundOnFailure($user, $debit, "AI hỗ trợ viết bài ({$outcome})", "postrf_{$debit->id}")->id;
            }

            $locked->update([
                'status' => AiPostRequest::FAILED,
                'outcome' => $outcome,
                'free_slot' => null,
                'refund_transaction_id' => $refundId,
            ]);
        });
    }

    /** Refund requests whose process died between reservation and commit. */
    public function releaseStale(?int $userId = null): int
    {
        $stale = AiPostRequest::where('status', AiPostRequest::PROCESSING)
            ->where('updated_at', '<', now()->subSeconds((int) config('ai.post_generator.stale_after_seconds', 180)))
            ->when($userId, fn ($query) => $query->where('user_id', $userId))
            ->get();
        $stale->each(fn (AiPostRequest $request) => $this->release($request, 'STALE_REQUEST'));

        return $stale->count();
    }

    /** Drop expired drafts, then old request rows (coin transactions are kept). */
    public function purge(): int
    {
        $drafts = AiPostRequest::whereNotNull('result')->where('result_expires_at', '<=', now())
            ->update(['result' => null, 'result_expires_at' => null]);
        AiPostRequest::where('status', '!=', AiPostRequest::PROCESSING)
            // Rows inside the free window are the record of who already used a free turn.
            ->where('created_at', '<', now()->subDays(max(
                (int) config('ai.post_generator.request_retention_days', 7),
                (int) ceil($this->settings->freeResetHours(self::FEATURE) / 24) + 1
            )))
            ->delete();

        return $drafts;
    }

    private function replay(User $user, AiPostRequest $request): array
    {
        if ($request->outcome === PostOutcome::SAFETY_REFUSAL) {
            return $this->refusal($user, 0, false);
        }
        if ($request->result_expires_at === null || $request->result_expires_at->isPast() || $request->result === null) {
            return $this->error($user, 409, 'REQUEST_EXPIRED', 'Kết quả của yêu cầu này không còn được lưu. Hãy tạo yêu cầu mới.');
        }

        return $this->success($user, $request, $request->result, 0, false);
    }

    private function success(User $user, AiPostRequest $request, array $result, int $charged, bool $free): array
    {
        $status = $this->status($user);

        return [200, [
            'status' => 'success',
            'data' => [
                'mode' => $request->mode,
                ...$result,
                'usage' => ['free_limit' => $status['free_limit'], 'free_remaining' => $status['free_remaining']],
                'billing' => ['charged' => $charged, 'used_free' => $free, 'balance' => $status['balance']],
                'assistant' => $status,
            ],
        ]];
    }

    /** A refusal is billed like a generation; say exactly what it cost. */
    private function refusal(User $user, int $charged, bool $free): array
    {
        $cost = $free ? ' Lượt miễn phí hôm nay đã được tính.' : ($charged > 0 ? " Bạn đã bị tính {$charged} Coin cho lượt này." : '');

        return $this->error($user, 422, PostOutcome::SAFETY_REFUSAL, 'AI từ chối viết nội dung này do vi phạm quy định an toàn.'.$cost, ['charged' => $charged, 'used_free' => $free]);
    }

    private function failure(User $user, string $outcome): array
    {
        [$status, $message] = match ($outcome) {
            PostOutcome::OFF_TOPIC => [422, 'Chủ đề này chưa phù hợp để viết bài cho cộng đồng đọc truyện.'],
            PostOutcome::AUTH_ERROR => [503, 'Dịch vụ AI đang cấu hình sai. Vui lòng báo Admin.'],
            PostOutcome::TIMEOUT => [504, 'AI phản hồi quá lâu. Vui lòng thử lại.'],
            PostOutcome::INVALID_RESPONSE => [502, 'AI trả về nội dung không hợp lệ. Vui lòng thử lại.'],
            default => [503, 'AI chưa thể trả lời lúc này. Vui lòng thử lại.'],
        };

        return $this->error($user, $status, $outcome, $message.' Bạn không bị trừ Coin.');
    }

    private function unavailable(User $user): array
    {
        return $this->error($user, 503, 'AI_DISABLED', 'Trợ lý viết bài hiện chưa sẵn sàng. Bạn không bị trừ Coin.');
    }

    private function error(User $user, int $status, string $code, string $message, array $billing = ['charged' => 0, 'used_free' => false]): array
    {
        return [$status, [
            'status' => 'error',
            'error_code' => $code,
            'message' => $message,
            'data' => ['billing' => $billing, 'assistant' => $this->status($user)],
        ]];
    }

    private function today(): string
    {
        return $this->quotaManager->quotaDateString();
    }
}
