<?php

namespace App\Services\AI;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AI\Contracts\AiCoinBillingServiceInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

class AiQuotaManager
{
    public const RESERVATION_TTL_SECONDS = 300;

    public function __construct(
        protected AiProviderManager $providerManager,
        protected AiCoinBillingServiceInterface $billingService,
        protected GeminiClient $geminiClient
    ) {}

    public function getQuotaTimezone(): string
    {
        $tz = config('ai.quota.timezone', 'Asia/Ho_Chi_Minh');

        return is_string($tz) && trim($tz) !== '' ? trim($tz) : 'Asia/Ho_Chi_Minh';
    }

    public function quotaNow(): CarbonImmutable
    {
        return CarbonImmutable::now($this->getQuotaTimezone());
    }

    public function quotaDateString(): string
    {
        return $this->quotaNow()->toDateString();
    }

    public function quotaEndOfDay(): CarbonImmutable
    {
        return $this->quotaNow()->endOfDay();
    }

    public function getNextQuotaResetIso(): string
    {
        return $this->quotaNow()->addDay()->startOfDay()->toIso8601String();
    }

    /**
     * Build a non-PII HMAC-SHA256 hash identifying the guest or user actor.
     * Never uses a static fallback salt outside the testing environment.
     */
    public function buildActorKeyHash(?User $user, ?string $ipAddress): string
    {
        $salt = (string) config('app.key', '');
        if (trim($salt) === '') {
            if (app()->environment('testing')) {
                $salt = 'testing-only-ephemeral-salt';
            } else {
                throw new RuntimeException('APP_KEY chưa được cấu hình; không thể băm định danh AI actor an toàn.');
            }
        }

        if ($user) {
            return hash_hmac('sha256', "user:{$user->id}", $salt);
        }

        $ip = trim((string) ($ipAddress ?: 'unknown'));

        return hash_hmac('sha256', "guest:{$ip}", $salt);
    }

    /**
     * Backward-compatible alias for reserving 1 quota unit.
     */
    public function attemptConsume(string $feature, string $model, ?User $user = null, ?string $ipAddress = null, ?string $idempotencyKey = null): array
    {
        return $this->reserve($feature, $model, $user, $ipAddress, $idempotencyKey);
    }

    /**
     * Atomically reserve 1 quota unit before calling Gemini.
     * Callers MUST call commit($reservation_id) when Gemini returns a valid result,
     * or release($reservation_id) when Gemini fails (429/503/timeout/invalid JSON).
     *
     * @return array{
     *   allowed: bool,
     *   reason: string,
     *   mode: 'free'|'paid'|'denied',
     *   reservation_id: ?string,
     *   should_fallback: bool,
     *   http_status: int,
     *   remaining_free_today: int,
     *   actor_key_hash: string
     * }
     */
    public function reserve(
        string $feature,
        string $model,
        ?User $user = null,
        ?string $ipAddress = null,
        ?string $idempotencyKey = null
    ): array {
        $actorHash = $this->buildActorKeyHash($user, $ipAddress);

        if (! $this->providerManager->isFeatureEnabled($feature) || ! $this->providerManager->isProviderReady()) {
            return $this->deny('AI_DISABLED', $feature, $actorHash, 200, $feature === 'search');
        }

        if ($this->geminiClient->isCircuitOpen($model)) {
            return $this->deny('AI_CIRCUIT_OPEN', $feature, $actorHash, 200, $feature === 'search');
        }

        // 1. Per-user / Per-guest RPM limiter (strictly below global limits)
        $userRpmLimit = $this->getUserRpmLimit($feature);
        $userRpmKey = "ai:rpm:actor:{$feature}:{$actorHash}";
        if ($userRpmLimit > 0 && RateLimiter::tooManyAttempts($userRpmKey, $userRpmLimit)) {
            return $this->deny('AI_USER_RPM_EXCEEDED', $feature, $actorHash, $feature === 'search' ? 200 : 429, $feature === 'search');
        }

        // 2. Global Model RPM limiter (strictly below Google dashboard RPM)
        $globalRpmLimit = $this->getGlobalModelRpmLimit($model);
        $globalRpmKey = "ai:rpm:global:{$model}";
        if ($globalRpmLimit > 0 && RateLimiter::tooManyAttempts($globalRpmKey, $globalRpmLimit)) {
            return $this->deny('AI_GLOBAL_RPM_EXCEEDED', $feature, $actorHash, $feature === 'search' ? 200 : 503, $feature === 'search');
        }

        // 3. Atomic concurrency lock for replay check, daily quota & global daily cap
        $lock = Cache::lock("ai:quota_lock:{$feature}:{$actorHash}", 5);
        if (! $lock->get()) {
            return $this->deny('AI_CONCURRENT_REQUEST_BLOCKED', $feature, $actorHash, $feature === 'search' ? 200 : 429, $feature === 'search');
        }

        try {
            // Replay guard when explicit X-Idempotency-Key is supplied
            $cleanIdemKey = $idempotencyKey !== null ? trim($idempotencyKey) : '';
            $idemCacheKey = null;
            if ($cleanIdemKey !== '') {
                $idemCacheKey = 'ai:quota_idem:' . hash('sha256', "{$feature}:{$actorHash}:{$cleanIdemKey}");
                if (Cache::has($idemCacheKey)) {
                    return $this->deny('AI_REPLAY_BLOCKED', $feature, $actorHash, $feature === 'search' ? 200 : 429, $feature === 'search');
                }
            }

            $today = $this->quotaDateString();
            $expiresAt = $this->quotaEndOfDay();

            // Check global model daily cap first
            $globalDailyCap = $this->getGlobalModelDailyCap($model);
            $globalDailyKey = "ai:daily:global:{$model}:{$today}";
            $globalUsed = (int) Cache::get($globalDailyKey, 0);

            if ($globalDailyCap !== null && $globalUsed >= $globalDailyCap) {
                return $this->deny('AI_GLOBAL_DAILY_CAP_EXCEEDED', $feature, $actorHash, $feature === 'search' ? 200 : 503, $feature === 'search');
            }

            // Check feature daily free quota policy (2/day for search; null/unconfigured for others)
            $freeDailyLimit = $this->getFeatureFreeDailyLimit($feature);
            if ($freeDailyLimit === null) {
                return $this->deny('AI_QUOTA_POLICY_UNCONFIGURED', $feature, $actorHash, 403, false);
            }

            [$userDailyKey, $userExpiresAt] = $this->freeCounter($feature, $actorHash);
            $userUsed = (int) Cache::get($userDailyKey, 0);

            if ($userUsed < $freeDailyLimit) {
                $reservationId = (string) Str::uuid();

                Cache::put($userDailyKey, $userUsed + 1, $userExpiresAt);
                if ($userUsed === 0) {
                    Cache::put("{$userDailyKey}:until", $userExpiresAt->toIso8601String(), $userExpiresAt);
                }
                Cache::put($globalDailyKey, $globalUsed + 1, $expiresAt);
                Cache::put($this->reservationKey($reservationId), [
                    'state' => 'reserved',
                    'scope' => 'actor_and_global',
                    'feature' => $feature,
                    'model' => $model,
                    'actor_hash' => $actorHash,
                    'user_daily_key' => $userDailyKey,
                    'user_expires_at' => $userExpiresAt->toIso8601String(),
                    'global_daily_key' => $globalDailyKey,
                    'idem_cache_key' => $idemCacheKey,
                    'expires_at' => $expiresAt->toIso8601String(),
                    'mode' => 'free',
                ], self::RESERVATION_TTL_SECONDS);

                if ($idemCacheKey !== null) {
                    Cache::put($idemCacheKey, $reservationId, self::RESERVATION_TTL_SECONDS);
                }

                if ($userRpmLimit > 0) {
                    RateLimiter::hit($userRpmKey, 60);
                }
                if ($globalRpmLimit > 0) {
                    RateLimiter::hit($globalRpmKey, 60);
                }

                return [
                    'allowed' => true,
                    'reason' => 'FREE_QUOTA_RESERVED',
                    'mode' => 'free',
                    'reservation_id' => $reservationId,
                    'should_fallback' => false,
                    'http_status' => 200,
                    'remaining_free_today' => max(0, $freeDailyLimit - ($userUsed + 1)),
                    'actor_key_hash' => $actorHash,
                ];
            }

            // Free daily quota exhausted: check approved paid billing eligibility (without deducting Coin in Phase 0)
            $approvedPrice = $this->billingService->getApprovedPrice($feature);
            if ($approvedPrice === null || ! $user) {
                return $this->deny('AI_FREE_QUOTA_EXHAUSTED', $feature, $actorHash, $feature === 'search' ? 200 : 429, $feature === 'search');
            }

            if (! $this->billingService->hasSufficientCoins($user, $feature)) {
                return $this->deny('AI_INSUFFICIENT_COINS', $feature, $actorHash, $feature === 'search' ? 200 : 402, $feature === 'search');
            }

            $reservationId = (string) Str::uuid();
            Cache::put($globalDailyKey, $globalUsed + 1, $expiresAt);
            Cache::put($this->reservationKey($reservationId), [
                'state' => 'reserved',
                'scope' => 'global_only',
                'feature' => $feature,
                'model' => $model,
                'actor_hash' => $actorHash,
                'user_daily_key' => null,
                'global_daily_key' => $globalDailyKey,
                'idem_cache_key' => $idemCacheKey,
                'expires_at' => $expiresAt->toIso8601String(),
                'mode' => 'paid',
            ], self::RESERVATION_TTL_SECONDS);

            if ($idemCacheKey !== null) {
                Cache::put($idemCacheKey, $reservationId, self::RESERVATION_TTL_SECONDS);
            }

            if ($userRpmLimit > 0) {
                RateLimiter::hit($userRpmKey, 60);
            }
            if ($globalRpmLimit > 0) {
                RateLimiter::hit($globalRpmKey, 60);
            }

            return [
                'allowed' => true,
                'reason' => 'PAID_QUOTA_RESERVED',
                'mode' => 'paid',
                'reservation_id' => $reservationId,
                'should_fallback' => false,
                'http_status' => 200,
                'remaining_free_today' => 0,
                'actor_key_hash' => $actorHash,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Atomically reserve global RPM and daily cap for a shared model call (e.g. embedding in hybrid search).
     *
     * @return array{allowed: bool, reason: string, reservation_id: ?string}
     */
    public function reserveGlobalModelQuota(string $model): array
    {
        if ($this->geminiClient->isCircuitOpen($model)) {
            return [
                'allowed' => false,
                'reason' => 'AI_CIRCUIT_OPEN',
                'reservation_id' => null,
            ];
        }

        $globalRpmLimit = $this->getGlobalModelRpmLimit($model);
        $globalRpmKey = "ai:rpm:global:{$model}";
        if ($globalRpmLimit > 0 && RateLimiter::tooManyAttempts($globalRpmKey, $globalRpmLimit)) {
            return [
                'allowed' => false,
                'reason' => 'AI_GLOBAL_RPM_EXCEEDED',
                'reservation_id' => null,
            ];
        }

        $lock = Cache::lock("ai:global_quota_lock:{$model}", 5);
        if (! $lock->get()) {
            return [
                'allowed' => false,
                'reason' => 'AI_CONCURRENT_REQUEST_BLOCKED',
                'reservation_id' => null,
            ];
        }

        try {
            $today = $this->quotaDateString();
            $expiresAt = $this->quotaEndOfDay();
            $globalDailyCap = $this->getGlobalModelDailyCap($model);
            $globalDailyKey = "ai:daily:global:{$model}:{$today}";
            $globalUsed = (int) Cache::get($globalDailyKey, 0);

            if ($globalDailyCap !== null && $globalUsed >= $globalDailyCap) {
                return [
                    'allowed' => false,
                    'reason' => 'AI_GLOBAL_DAILY_CAP_EXCEEDED',
                    'reservation_id' => null,
                ];
            }

            $reservationId = (string) Str::uuid();
            Cache::put($globalDailyKey, $globalUsed + 1, $expiresAt);
            Cache::put($this->reservationKey($reservationId), [
                'state' => 'reserved',
                'scope' => 'global_only',
                'feature' => 'embedding',
                'model' => $model,
                'actor_hash' => 'global',
                'user_daily_key' => null,
                'global_daily_key' => $globalDailyKey,
                'expires_at' => $expiresAt->toIso8601String(),
                'mode' => 'global',
            ], self::RESERVATION_TTL_SECONDS);

            if ($globalRpmLimit > 0) {
                RateLimiter::hit($globalRpmKey, 60);
            }

            return [
                'allowed' => true,
                'reason' => 'GLOBAL_QUOTA_RESERVED',
                'reservation_id' => $reservationId,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Confirm a reserved quota slot after upstream AI succeeded.
     * Terminal transition: once committed, release() will never refund the slot.
     */
    public function commit(?string $reservationId): bool
    {
        if (! is_string($reservationId) || trim($reservationId) === '') {
            return false;
        }

        $resLock = Cache::lock("ai:quota_res_lock:{$reservationId}", 5);
        if (! $resLock->get()) {
            return false;
        }

        try {
            $resKey = $this->reservationKey($reservationId);
            $record = Cache::get($resKey);

            if (! is_array($record) || ($record['state'] ?? null) !== 'reserved') {
                return false;
            }

            $record['state'] = 'committed';
            $record['committed_at'] = now()->toIso8601String();
            Cache::put($resKey, $record, self::RESERVATION_TTL_SECONDS);

            return true;
        } finally {
            $resLock->release();
        }
    }

    /**
     * Atomically release a reserved quota slot on upstream AI failure.
     * Strictly prevents double release and refuses release if already committed.
     */
    public function release(?string $reservationId): bool
    {
        if (! is_string($reservationId) || trim($reservationId) === '') {
            return false;
        }

        $resLock = Cache::lock("ai:quota_res_lock:{$reservationId}", 5);
        if (! $resLock->get()) {
            return false;
        }

        try {
            $resKey = $this->reservationKey($reservationId);
            $record = Cache::get($resKey);

            // Idempotent & commit-safe: only 'reserved' state can be released
            if (! is_array($record) || ($record['state'] ?? null) !== 'reserved') {
                return false;
            }

            $counterLockName = ($record['scope'] ?? 'actor_and_global') === 'global_only'
                ? "ai:global_quota_lock:{$record['model']}"
                : "ai:quota_lock:{$record['feature']}:{$record['actor_hash']}";

            $counterLock = Cache::lock($counterLockName, 5);
            if (! $counterLock->get()) {
                return false;
            }

            try {
                $ttlTarget = $this->quotaEndOfDay();
                if (($record['mode'] ?? null) === 'free' && ! empty($record['user_daily_key'])) {
                    $currentUserUsed = (int) Cache::get($record['user_daily_key'], 0);
                    if ($currentUserUsed > 0) {
                        Cache::put($record['user_daily_key'], $currentUserUsed - 1, CarbonImmutable::parse($record['user_expires_at'] ?? $ttlTarget));
                    }
                }

                if (! empty($record['global_daily_key'])) {
                    $currentGlobalUsed = (int) Cache::get($record['global_daily_key'], 0);
                    if ($currentGlobalUsed > 0) {
                        Cache::put($record['global_daily_key'], $currentGlobalUsed - 1, $ttlTarget);
                    }
                }

                // Allow user retry after a clean upstream failure release
                if (! empty($record['idem_cache_key'])) {
                    Cache::forget($record['idem_cache_key']);
                }

                $record['state'] = 'released';
                $record['released_at'] = now()->toIso8601String();
                Cache::put($resKey, $record, self::RESERVATION_TTL_SECONDS);

                return true;
            } finally {
                $counterLock->release();
            }
        } finally {
            $resLock->release();
        }
    }

    public function getRemainingFreeDailyQuota(string $feature, ?User $user = null, ?string $ipAddress = null): int
    {
        $limit = $this->getFeatureFreeDailyLimit($feature);
        if ($limit === null) {
            return 0;
        }

        $actorHash = $this->buildActorKeyHash($user, $ipAddress);
        [$key] = $this->freeCounter($feature, $actorHash);

        return max(0, $limit - (int) Cache::get($key, 0));
    }

    /**
     * Cache key of an actor's used free turns and when it expires: end of day, or a window of
     * free_reset_hours starting at the first use.
     *
     * @return array{0:string,1:CarbonImmutable}
     */
    protected function freeCounter(string $feature, string $actorHash): array
    {
        $hours = max(0, (int) SystemSetting::get("ai.quota.features.{$feature}.free_reset_hours", 0));
        if ($hours === 0) {
            return ["ai:daily:actor:{$feature}:{$actorHash}:{$this->quotaDateString()}", $this->quotaEndOfDay()];
        }

        $key = "ai:window:actor:{$feature}:{$actorHash}";
        $until = Cache::get("{$key}:until");

        return [$key, $until ? CarbonImmutable::parse($until) : $this->quotaNow()->addHours($hours)];
    }

    public function getFeatureFreeDailyLimit(string $feature): ?int
    {
        $settingVal = SystemSetting::get("ai.quota.features.{$feature}.free_daily_limit");
        if ($settingVal !== null && is_numeric($settingVal)) {
            return max(0, (int) $settingVal);
        }

        $configVal = config("ai.quota.features.{$feature}.free_daily_limit");
        if ($configVal !== null && is_numeric($configVal)) {
            return max(0, (int) $configVal);
        }

        return null;
    }

    public function getUserRpmLimit(string $feature): int
    {
        $settingVal = SystemSetting::get("ai.quota.features.{$feature}.rpm_limit");
        if ($settingVal !== null && is_numeric($settingVal)) {
            return max(0, (int) $settingVal);
        }

        return max(0, (int) config("ai.quota.features.{$feature}.rpm_limit", 3));
    }

    public function getGlobalModelRpmLimit(string $model): int
    {
        $settingVal = SystemSetting::get("ai.quota.global_rpm.{$model}");
        if ($settingVal !== null && is_numeric($settingVal)) {
            return max(0, (int) $settingVal);
        }

        $map = config('ai.quota.global_rpm', []);

        return max(0, (int) ($map[$model] ?? 3));
    }

    public function getGlobalModelDailyCap(string $model): ?int
    {
        $settingVal = SystemSetting::get("ai.quota.global_daily_cap.{$model}");
        if ($settingVal !== null && is_numeric($settingVal)) {
            return max(0, (int) $settingVal);
        }

        $map = config('ai.quota.global_daily_cap', []);
        $configVal = $map[$model] ?? null;

        return is_numeric($configVal) ? max(0, (int) $configVal) : null;
    }

    protected function reservationKey(string $reservationId): string
    {
        return "ai:quota_res:{$reservationId}";
    }

    /**
     * @return array{
     *   allowed: bool,
     *   reason: string,
     *   mode: 'denied',
     *   reservation_id: null,
     *   should_fallback: bool,
     *   http_status: int,
     *   remaining_free_today: int,
     *   actor_key_hash: string
     * }
     */
    protected function deny(string $reason, string $feature, string $actorHash, int $httpStatus, bool $shouldFallback): array
    {
        return [
            'allowed' => false,
            'reason' => $reason,
            'mode' => 'denied',
            'reservation_id' => null,
            'should_fallback' => $shouldFallback,
            'http_status' => $httpStatus,
            'remaining_free_today' => 0,
            'actor_key_hash' => $actorHash,
        ];
    }
}
