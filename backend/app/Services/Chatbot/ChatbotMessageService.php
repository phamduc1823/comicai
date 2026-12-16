<?php

namespace App\Services\Chatbot;

use App\Exceptions\InsufficientCoinsException;
use App\Models\ChatbotMessage;
use App\Models\ChatbotRequest;
use App\Models\CoinTransaction;
use App\Models\User;
use App\Services\AI\AiFeatureSettings;
use App\Services\AI\AiProviderManager;
use App\Services\AI\AiQuotaManager;
use App\Services\AI\Contracts\AiCoinBillingServiceInterface;
use App\Services\AI\DTO\AiRequestOptions;
use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\PromptManager;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * AI comic chat: reserve (free slot or Coin debit) → call provider → commit, or release/refund.
 * No database transaction is held while the provider is being called.
 */
class ChatbotMessageService
{
    public const FEATURE = 'chatbot';

    public function __construct(
        protected ChatbotContextBuilder $contextBuilder,
        protected AiProviderManager $providerManager,
        protected AiQuotaManager $quotaManager,
        protected AiCoinBillingServiceInterface $billing,
        protected WalletServiceInterface $wallet,
        protected PromptManager $promptManager,
        protected AiFeatureSettings $settings
    ) {}

    public function today(): string
    {
        return $this->quotaManager->quotaDateString();
    }

    public function isAvailable(): bool
    {
        return $this->providerManager->isFeatureEnabled(self::FEATURE) && $this->providerManager->isProviderReady();
    }

    /** @return array<string, mixed> */
    public function status(User $user): array
    {
        $this->releaseStale($user->id);
        $used = $this->settings->scopeUsedFree(ChatbotRequest::query(), self::FEATURE, $user->id, $this->today());
        $freeLimit = $this->settings->freeLimit(self::FEATURE);
        $freeRemaining = max(0, $freeLimit - (clone $used)->count());

        return [
            'ai_available' => $this->isAvailable(),
            'free_limit' => $freeLimit,
            'free_remaining' => $freeRemaining,
            'free_reset_hours' => $this->settings->freeResetHours(self::FEATURE),
            'price' => (int) $this->billing->getApprovedPrice(self::FEATURE),
            'balance' => $this->wallet->getBalance($user),
            'max_message_length' => (int) config('ai.chatbot.max_message_length', 500),
            'next_reset_at' => $this->settings->nextFreeAt($used, self::FEATURE, $this->quotaManager->getNextQuotaResetIso()),
        ];
    }

    /** @return array<int, array<string, mixed>> today's messages of this user only */
    public function history(User $user): array
    {
        $this->purgeOldMessages($user->id);

        return ChatbotMessage::where('user_id', $user->id)
            ->where('chat_date', $this->today())
            ->orderBy('id')
            ->get()
            ->map(fn (ChatbotMessage $m) => $this->present($m))
            ->all();
    }

    public function clear(User $user): void
    {
        // Messages only: the request rows keep the quota and billing record.
        ChatbotMessage::where('user_id', $user->id)->delete();
    }

    /**
     * @return array{0:int,1:array<string,mixed>} HTTP status and response body
     */
    public function send(User $user, string $message, string $clientRequestId): array
    {
        $lock = Cache::lock("chatbot:inflight:{$user->id}", (int) config('ai.chatbot.stale_after_seconds', 180));
        if (! $lock->get()) {
            return $this->error($user, 409, 'CHAT_IN_PROGRESS', 'Tin nhắn trước đang được xử lý. Vui lòng đợi trong giây lát.');
        }

        try {
            // A client that disconnects must not leave a debit without a commit or refund.
            ignore_user_abort(true);

            return $this->process($user, $this->redact($message), $clientRequestId);
        } finally {
            $lock->release();
        }
    }

    private function process(User $user, string $message, string $clientRequestId): array
    {
        $this->releaseStale($user->id);
        $this->purgeOldMessages($user->id);
        $hash = hash('sha256', $message);

        $existing = ChatbotRequest::where('user_id', $user->id)->where('client_request_id', $clientRequestId)->first();
        if ($existing) {
            if (! hash_equals($existing->message_hash, $hash)) {
                return $this->error($user, 422, 'IDEMPOTENCY_MISMATCH', 'Mã yêu cầu đã được dùng cho một tin nhắn khác.');
            }
            if ($existing->status === ChatbotRequest::COMPLETED) {
                return $this->replay($user, $existing);
            }
            if ($existing->status === ChatbotRequest::PROCESSING) {
                return $this->error($user, 409, 'CHAT_IN_PROGRESS', 'Tin nhắn này đang được xử lý.');
            }
        }

        $history = ChatbotMessage::where('user_id', $user->id)
            ->where('chat_date', $this->today())
            ->orderByDesc('id')->limit(6)->get()->reverse()->values();
        $lastCards = $history->where('role', 'assistant')->last()?->comics ?? [];

        $context = $this->contextBuilder->build($message, array_column($lastCards, 'id'));

        // Refusals and "not found" never reach the provider and cost nothing.
        if ($context['kind'] !== ChatbotContextBuilder::READY) {
            return $this->unbilled($user, $context['kind'], $context['reply']);
        }

        if (! $this->isAvailable()) {
            return $this->error($user, 503, 'AI_DISABLED', 'Chat với AI hiện chưa sẵn sàng. Bạn không bị trừ Coin.');
        }

        $unbilledToday = ChatbotRequest::where('user_id', $user->id)
            ->where('quota_date', $this->today())
            ->whereIn('error_code', ['AI_OUT_OF_SCOPE', 'AI_NO_DATA'])
            ->count();
        if ($unbilledToday >= (int) config('ai.chatbot.max_unbilled_per_day', 10)) {
            return $this->error($user, 429, 'CHAT_DAILY_LIMIT', 'Hôm nay bạn đã gửi quá nhiều câu hỏi ngoài phạm vi. Vui lòng quay lại vào ngày mai.');
        }

        $models = $this->allowedModels();
        if ($models === []) {
            return $this->error($user, 503, 'AI_DISABLED', 'Chat với AI hiện chưa sẵn sàng. Bạn không bị trừ Coin.');
        }

        // Reserve provider quota before any Coin, so "everything busy" never charges.
        $slot = $this->nextModel($models);
        if ($slot === null) {
            return $this->error($user, 503, 'AI_BUSY', 'Dịch vụ AI đang quá tải. Vui lòng thử lại sau. Bạn không bị trừ Coin.');
        }

        try {
            $request = $this->reserve($user, $clientRequestId, $hash, $existing);
        } catch (InsufficientCoinsException) {
            $this->quotaManager->release($slot['reservation_id']);

            return $this->error($user, 402, 'INSUFFICIENT_COINS', 'Số dư Coin không đủ. Vui lòng nạp thêm Coin để tiếp tục trò chuyện.');
        } catch (Throwable $e) {
            $this->quotaManager->release($slot['reservation_id']);
            throw $e;
        }

        $reply = $this->askWithFallback($user, $request, $slot, $models, $message, $context, $history->all());
        if ($reply === null) {
            $this->release($request, 'AI_PROVIDER_FAILED');

            return $this->error($user, 503, 'AI_PROVIDER_FAILED', 'AI chưa thể trả lời lúc này. Bạn không bị trừ Coin, hãy thử lại.');
        }

        if ($reply['status'] !== 'answered') {
            $this->release($request, $reply['status'] === 'out_of_scope' ? 'AI_OUT_OF_SCOPE' : 'AI_NO_DATA');

            return $this->unbilled($user, $reply['status'], $reply['answer']);
        }

        $cards = collect($context['comics'])
            ->pluck('card')
            // For a list request every related comic is shown, whichever ones the model mentions.
            ->when(! $context['list'], fn ($cards) => $cards->whereIn('id', $reply['comic_ids']))
            ->values()->all();

        try {
            $messages = $this->commit($request, $message, $reply['answer'], $cards);
        } catch (Throwable $e) {
            $this->release($request, 'CHAT_SAVE_FAILED');
            throw $e;
        }

        return [200, [
            'status' => 'success',
            'data' => [
                'outcome' => 'answered',
                'charged' => $request->coin_cost,
                'messages' => $messages,
                ...$this->status($user),
            ],
        ]];
    }

    /** @return array<int, string> the configured chain minus models the platform does not allow */
    private function allowedModels(): array
    {
        return array_values(array_filter((array) config('ai.chatbot.models', []), function ($model) {
            try {
                $this->providerManager->assertModelAllowed((string) $model, 'generateContent');

                return true;
            } catch (Throwable) {
                return false;
            }
        }));
    }

    /**
     * Take the next model that still has quota off the queue.
     *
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

    /** Try each model in turn until one answers. The user is charged once, whatever the count. */
    private function askWithFallback(User $user, ChatbotRequest $request, array $slot, array $queue, string $message, array $context, array $history): ?array
    {
        $deadline = microtime(true) + (int) config('ai.chatbot.fallback_budget_seconds', 25);

        while ($slot !== null) {
            $timeout = (int) min((int) config('ai.chatbot.timeout', 10), ceil($deadline - microtime(true)));

            try {
                $reply = $this->ask($user, $request, $slot['model'], $message, $context, $history, $timeout);
                $this->quotaManager->commit($slot['reservation_id']);

                return $reply;
            } catch (Throwable $e) {
                Log::warning('Chatbot provider call failed', [
                    'chatbot_request_id' => $request->id,
                    'model' => $slot['model'],
                    'error' => $e instanceof AiProviderException ? $e->errorCode : get_class($e),
                ]);
                $this->quotaManager->release($slot['reservation_id']);

                // A safety block or a bad key would be the same elsewhere: stop here.
                if ($e instanceof AiProviderException
                    && (in_array($e->errorCode, ['AI_SAFETY_BLOCKED', 'AI_KEY_MISSING'], true) || $e->httpStatus === 401)) {
                    return null;
                }

                $slot = $deadline - microtime(true) >= 2 ? $this->nextModel($queue) : null;
            }
        }

        return null;
    }

    /**
     * Take today's free slot, otherwise debit Coin. Row and debit are written atomically.
     */
    private function reserve(User $user, string $clientRequestId, string $hash, ?ChatbotRequest $retry): ChatbotRequest
    {
        // Creates the wallet (and welcome bonus) outside the billing transaction.
        $this->wallet->getOrCreateWallet($user);
        $today = $this->today();

        $attributes = [
            'message_hash' => $hash,
            'quota_date' => $today,
            'status' => ChatbotRequest::PROCESSING,
            'attempt' => $retry ? $retry->attempt + 1 : 1,
            'debit_transaction_id' => null,
            'refund_transaction_id' => null,
            'error_code' => null,
        ];
        $write = function (array $extra) use ($user, $clientRequestId, $retry, $attributes): ChatbotRequest {
            $request = $retry
                ? ChatbotRequest::findOrFail($retry->id)
                : new ChatbotRequest(['user_id' => $user->id, 'client_request_id' => $clientRequestId]);
            $request->forceFill($attributes + $extra)->save();

            return $request;
        };

        // A retried row starts a new free window from now.
        $attributes['created_at'] = now();
        $used = $this->settings->scopeUsedFree(ChatbotRequest::query(), self::FEATURE, $user->id, $today)->count();

        if ($used < $this->settings->freeLimit(self::FEATURE)) {
            $slot = 1 + (int) ChatbotRequest::where('user_id', $user->id)->where('quota_date', $today)->max('free_slot');
            try {
                return DB::transaction(fn () => $write([
                    'free_slot' => $slot,
                    'charge_type' => ChatbotRequest::FREE,
                    'coin_cost' => 0,
                ]));
            } catch (UniqueConstraintViolationException) {
                // Another request took this free turn: fall through to the paid path.
            }
        }

        return DB::transaction(function () use ($user, $write) {
            $price = (int) $this->billing->getApprovedPrice(self::FEATURE);
            $request = $write(['free_slot' => null, 'charge_type' => ChatbotRequest::PAID, 'coin_cost' => $price]);

            $debit = $this->billing->charge($user, self::FEATURE, "chat_{$request->id}_{$request->attempt}", [
                'reference_type' => 'chatbot_request',
                'reference_id' => $request->id,
                'attempt' => $request->attempt,
            ]);
            $request->update(['debit_transaction_id' => $debit['transaction_id']]);

            return $request;
        });
    }

    /** Give back the free slot or refund the Coin, exactly once. */
    private function release(ChatbotRequest $request, string $errorCode): void
    {
        DB::transaction(function () use ($request, $errorCode) {
            $locked = ChatbotRequest::whereKey($request->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== ChatbotRequest::PROCESSING) {
                return;
            }

            $refundId = null;
            if ($locked->debit_transaction_id) {
                $user = User::findOrFail($locked->user_id);
                $debit = CoinTransaction::findOrFail($locked->debit_transaction_id);
                $refundId = $this->billing->refundOnFailure($user, $debit, $errorCode, "chatrf_{$debit->id}")->id;
            }

            $locked->update([
                'status' => ChatbotRequest::FAILED,
                'free_slot' => null,
                'refund_transaction_id' => $refundId,
                'error_code' => $errorCode,
            ]);
        });
    }

    /** Refund requests whose process died between reservation and commit. */
    public function releaseStale(?int $userId = null): int
    {
        $stale = ChatbotRequest::where('status', ChatbotRequest::PROCESSING)
            ->where('updated_at', '<', now()->subSeconds((int) config('ai.chatbot.stale_after_seconds', 180)))
            ->when($userId, fn ($query) => $query->where('user_id', $userId))
            ->get();
        $stale->each(fn (ChatbotRequest $request) => $this->release($request, 'CHAT_STALE'));

        return $stale->count();
    }

    public function purgeOldMessages(?int $userId = null): int
    {
        return ChatbotMessage::where('chat_date', '<', $this->today())
            ->when($userId, fn ($query) => $query->where('user_id', $userId))
            ->delete();
    }

    /**
     * @param array<int, ChatbotMessage> $history
     * @return array{status:string,answer:string,comic_ids:array<int,int>}
     */
    private function ask(User $user, ChatbotRequest $request, string $model, string $message, array $context, array $history, int $timeout): array
    {
        $prompt = $this->promptManager->build('comic_chat', [
            'query' => $message,
            'comics' => array_column($context['comics'], 'metadata'),
            'missing' => $context['missing'],
            'help' => $context['help'],
            'history' => array_map(fn (ChatbotMessage $m) => ['role' => $m->role, 'content' => $m->content], $history),
        ]);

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
            timeoutSeconds: max(1, $timeout),
            telemetryContext: [
                'user_id' => $user->id,
                'actor_type' => (string) $user->role,
                'actor_key_hash' => $this->quotaManager->buildActorKeyHash($user, null),
                'reference_type' => 'chatbot_request',
                'reference_id' => $request->id,
                'coin_transaction_id' => $request->debit_transaction_id,
            ],
        ));

        $status = $response->json['status'] ?? null;
        $answer = $response->json['answer'] ?? null;
        if (! in_array($status, ['answered', 'out_of_scope', 'no_data'], true)
            || ! is_string($answer) || trim($answer) === '' || $response->isTruncated()) {
            throw new RuntimeException('Invalid chatbot provider response.');
        }

        return [
            'status' => $status,
            'answer' => mb_substr(trim($answer), 0, 4000),
            'comic_ids' => array_map('intval', array_filter((array) ($response->json['comic_ids'] ?? []), 'is_numeric')),
        ];
    }

    private function commit(ChatbotRequest $request, string $question, string $answer, array $cards): array
    {
        return DB::transaction(function () use ($request, $question, $answer, $cards) {
            $locked = ChatbotRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ChatbotRequest::PROCESSING) {
                throw new RuntimeException('Chatbot request was already settled.');
            }

            $base = ['user_id' => $locked->user_id, 'chatbot_request_id' => $locked->id, 'chat_date' => $this->today()];
            $messages = [
                ChatbotMessage::create($base + ['role' => 'user', 'content' => $question, 'created_at' => now()]),
                ChatbotMessage::create($base + ['role' => 'assistant', 'content' => $this->redact($answer), 'comics' => $cards, 'created_at' => now()]),
            ];
            $locked->update(['status' => ChatbotRequest::COMPLETED]);

            return array_map(fn (ChatbotMessage $m) => $this->present($m), $messages);
        });
    }

    private function replay(User $user, ChatbotRequest $request): array
    {
        return [200, [
            'status' => 'success',
            'data' => [
                'outcome' => 'replayed',
                'charged' => 0,
                'messages' => $request->messages()->orderBy('id')->get()->map(fn ($m) => $this->present($m))->all(),
                ...$this->status($user),
            ],
        ]];
    }

    private function unbilled(User $user, string $outcome, string $reply): array
    {
        return [200, [
            'status' => 'success',
            'data' => [
                'outcome' => $outcome,
                'charged' => 0,
                'notice' => $reply,
                'messages' => [],
                ...$this->status($user),
            ],
        ]];
    }

    private function error(User $user, int $status, string $code, string $message): array
    {
        return [$status, [
            'status' => 'error',
            'error_code' => $code,
            'message' => $message,
            'data' => $this->status($user),
        ]];
    }

    private function present(ChatbotMessage $message): array
    {
        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $message->content,
            'comics' => $message->comics ?? [],
            'created_at' => $message->created_at?->toISOString(),
        ];
    }

    /** Strip secrets and personal identifiers before anything is stored or sent to the provider. */
    private function redact(string $text): string
    {
        return trim(preg_replace(
            [
                '/AIza[0-9A-Za-z\-_]{10,}|\bsk-[A-Za-z0-9\-_]{16,}|\bBearer\s+[A-Za-z0-9._\-|]{16,}/',
                '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
                '/\b\d(?:[ .\-]?\d){8,}\b/',
                '/((?:mật khẩu|password|otp)\s*(?:là|:|=)\s*)\S+/iu',
            ],
            ['[đã ẩn]', '[đã ẩn]', '[đã ẩn]', '$1[đã ẩn]'],
            $text
        ) ?? '');
    }
}
