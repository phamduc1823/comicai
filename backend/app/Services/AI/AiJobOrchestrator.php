<?php

namespace App\Services\AI;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Coordinates async AI background jobs: enforces feature kill-switch,
 * circuit breaker guard, concurrent job slot limit, and per-model queue pacing.
 */
class AiJobOrchestrator
{
    public function __construct(
        protected AiProviderManager $providerManager,
        protected GeminiClient $geminiClient,
        protected AiQuotaManager $quotaManager
    ) {}

    /**
     * Determine whether an async job for the given task & model may proceed now.
     *
     * @return array{can_run: bool, reason: string, release_seconds: int}
     */
    public function canDispatchOrRun(string $feature, string $model): array
    {
        if (! $this->providerManager->isFeatureEnabled($feature)) {
            return [
                'can_run' => false,
                'reason' => 'AI_DISABLED',
                'release_seconds' => 0,
            ];
        }

        if ($this->geminiClient->isCircuitOpen($model)) {
            return [
                'can_run' => false,
                'reason' => 'AI_CIRCUIT_OPEN',
                'release_seconds' => (int) config('ai.orchestrator.circuit_breaker.cooldown_seconds', 120),
            ];
        }

        $globalRpmLimit = $this->quotaManager->getGlobalModelRpmLimit($model);
        if ($globalRpmLimit > 0 && RateLimiter::tooManyAttempts("ai:rpm:global:{$model}", $globalRpmLimit)) {
            return [
                'can_run' => false,
                'reason' => 'AI_GLOBAL_RPM_EXCEEDED',
                'release_seconds' => 15,
            ];
        }

        $dailyCap = $this->quotaManager->getGlobalModelDailyCap($model);
        if ($dailyCap !== null) {
            $today = $this->quotaManager->quotaDateString();
            $used = (int) Cache::get("ai:daily:global:{$model}:{$today}", 0);
            if ($used >= $dailyCap) {
                return [
                    'can_run' => false,
                    'reason' => 'AI_GLOBAL_DAILY_CAP_EXCEEDED',
                    'release_seconds' => 300,
                ];
            }
        }

        return [
            'can_run' => true,
            'reason' => 'OK',
            'release_seconds' => 0,
        ];
    }

    /**
     * Acquire one of N concurrent execution slots for background AI jobs.
     */
    public function acquireConcurrencySlot(string $taskGroup, int $ttlSeconds = 60, ?int $maxSlots = null): ?Lock
    {
        $resolvedMaxSlots = max(1, $maxSlots ?? (int) config('ai.orchestrator.max_concurrent_jobs', 2));

        for ($slot = 0; $slot < $resolvedMaxSlots; $slot++) {
            $lock = Cache::lock("ai:job_slot:{$taskGroup}:{$slot}", $ttlSeconds);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /**
     * Atomically check and reserve pacing window for a model so concurrent workers respect RPM/TPM.
     * Uses Cache::lock() with timeout guard instead of unsynchronized Cache::get/put.
     */
    public function reservePacingDelaySeconds(string $model): int
    {
        $pacingMap = config('ai.orchestrator.job_pacing_delay_ms', []);
        $delayMs = (int) (is_array($pacingMap) ? ($pacingMap[$model] ?? 1500) : 1500);
        if ($delayMs <= 0) {
            return 0;
        }

        $lockWaitSeconds = max(1, (int) config('ai.orchestrator.lock_wait_seconds', 2));
        $lock = Cache::lock("ai:pacing_lock:{$model}", 5);

        try {
            $lock->block($lockWaitSeconds);
        } catch (LockTimeoutException) {
            return max(1, (int) ceil($delayMs / 1000));
        }

        try {
            $key = "ai:pacing:next_at:{$model}";
            $nowMs = (int) round(microtime(true) * 1000);
            $nextAllowedMs = (int) Cache::get($key, 0);

            if ($nextAllowedMs > $nowMs) {
                return max(1, (int) ceil(($nextAllowedMs - $nowMs) / 1000));
            }

            Cache::put($key, $nowMs + $delayMs, 60);

            return 0;
        } finally {
            $lock->release();
        }
    }

    /**
     * Atomically reserve a global RPM + daily cap slot for an async background job BEFORE calling Gemini.
     *
     * @return array{allowed: bool, reason: string, reservation_id: ?string}
     */
    public function reserveJobQuota(string $model): array
    {
        return $this->quotaManager->reserveGlobalModelQuota($model);
    }

    public function commitJobQuota(?string $reservationId): bool
    {
        return $this->quotaManager->commit($reservationId);
    }

    public function releaseJobQuota(?string $reservationId): bool
    {
        return $this->quotaManager->release($reservationId);
    }

    /**
     * Atomically increment global daily consumption using Cache::lock() and quota timezone.
     */
    public function recordGlobalJobConsumption(string $model): bool
    {
        $lockWaitSeconds = max(1, (int) config('ai.orchestrator.lock_wait_seconds', 2));
        $lock = Cache::lock("ai:global_quota_lock:{$model}", 5);

        try {
            $lock->block($lockWaitSeconds);
        } catch (LockTimeoutException) {
            return false;
        }

        try {
            $today = $this->quotaManager->quotaDateString();
            $key = "ai:daily:global:{$model}:{$today}";
            $used = (int) Cache::get($key, 0);
            Cache::put($key, $used + 1, $this->quotaManager->quotaEndOfDay());

            return true;
        } finally {
            $lock->release();
        }
    }

    public function resolveQueueName(string $priority = 'default'): string
    {
        return (string) config("ai.orchestrator.queues.{$priority}", 'ai-default');
    }

    /**
     * Evaluate atomic lock reliability for the active (or specified) Laravel cache driver.
     *
     * @return array{store: string, driver: string, supports_atomic_lock: bool, multi_worker_safe: bool, risk_note: string}
     */
    public function assessCacheDriverAtomicLock(?string $store = null): array
    {
        $storeName = $store ?: (string) config('cache.default', 'database');
        $driver = (string) config("cache.stores.{$storeName}.driver", $storeName);

        return match ($driver) {
            'redis' => [
                'store' => $storeName,
                'driver' => $driver,
                'supports_atomic_lock' => true,
                'multi_worker_safe' => true,
                'risk_note' => 'Redis hỗ trợ atomic lock phân tán (SET NX PX) ổn định cho nhiều worker.',
            ],
            'database' => [
                'store' => $storeName,
                'driver' => $driver,
                'supports_atomic_lock' => true,
                'multi_worker_safe' => true,
                'risk_note' => 'Database cache dùng bảng cache_locks có độ trễ DB nhất định khi contention cao; ưu tiên Redis khi chạy nhiều AI worker.',
            ],
            'file' => [
                'store' => $storeName,
                'driver' => $driver,
                'supports_atomic_lock' => true,
                'multi_worker_safe' => false,
                'risk_note' => 'File lock (flock) chỉ an toàn trên 1 node/local disk; KHÔNG an toàn cho multi-container hoặc NFS.',
            ],
            'array' => [
                'store' => $storeName,
                'driver' => $driver,
                'supports_atomic_lock' => true,
                'multi_worker_safe' => false,
                'risk_note' => 'Array cache chỉ tồn tại trong 1 PHP process (chỉ dùng cho PHPUnit testing).',
            ],
            default => [
                'store' => $storeName,
                'driver' => $driver,
                'supports_atomic_lock' => false,
                'multi_worker_safe' => false,
                'risk_note' => "Cache driver '{$driver}' chưa được xác minh atomic lock đa tiến trình.",
            ],
        };
    }
}
