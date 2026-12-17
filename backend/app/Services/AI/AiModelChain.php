<?php

namespace App\Services\AI;

use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\Exceptions\AiProviderReasonException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The one list of text models shared by AI search, AI chat and the post writer.
 * When a model fails, the caller takes the next one straight away.
 */
class AiModelChain
{
    public function __construct(
        protected AiProviderManager $providerManager,
        protected AiQuotaManager $quotaManager
    ) {}

    /**
     * Allowed models in configured order. A model that failed moments ago goes to the back, so the
     * next user does not wait for it again.
     *
     * @return array<int, string>
     */
    public function models(): array
    {
        return collect((array) config('ai.text_models.models', []))
            ->filter(function ($model) {
                try {
                    $this->providerManager->assertModelAllowed((string) $model, 'generateContent');

                    return true;
                } catch (Throwable) {
                    return false;
                }
            })
            ->sortBy(fn ($model) => Cache::has($this->failedKey($model)) ? 1 : 0)
            ->values()->all();
    }

    /**
     * Take the next model that still has quota off the queue.
     *
     * @param array<int, string> $queue
     * @return array{model:string,reservation_id:?string}|null
     */
    public function next(array &$queue): ?array
    {
        while (($model = array_shift($queue)) !== null) {
            $quota = $this->quotaManager->reserveGlobalModelQuota($model);
            if ($quota['allowed']) {
                return ['model' => $model, 'reservation_id' => $quota['reservation_id']];
            }
        }

        return null;
    }

    /** Remember a provider failure (busy, timeout, model gone). */
    public function reportFailure(string $model, Throwable $e): void
    {
        if ($e instanceof AiProviderException && ! $this->isFinal($e)
            && ($e->httpStatus === null || $e->httpStatus === 404 || $e->httpStatus === 429 || $e->httpStatus >= 500)) {
            Cache::put($this->failedKey($model), true, (int) config('ai.text_models.retry_after_seconds', 120));
        }
    }

    /** A safety block or a bad key would be the same on every model: stop there. */
    public function isFinal(Throwable $e): bool
    {
        return $e instanceof AiProviderException
            && (in_array($e->errorCode, ['AI_SAFETY_BLOCKED', 'AI_KEY_MISSING'], true)
                || $e->httpStatus === 401
                || ($e instanceof AiProviderReasonException && $e->providerReason === 'API_KEY_INVALID'));
    }

    private function failedKey(string $model): string
    {
        return "ai:model_failed:{$model}";
    }
}
