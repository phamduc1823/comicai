<?php

namespace App\Services\AI;

use App\Models\User;
use App\Services\AI\Contracts\AiCoinBillingServiceInterface;
use App\Services\AI\DTO\AiRequestLifecycleState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Unified AI Request Lifecycle Coordinator (Phase 0.7).
 *
 * Orchestrates request_id normalization, feature checks, atomic free quota reservation,
 * strictly-mocked Coin billing reservation (NO live Wallet/CoinTransaction writes in Phase 0.7),
 * provider execution, commit/release, and idempotent mock refund on failure.
 */
class AiRequestCoordinator
{
    public const STATE_TTL_SECONDS = 600;

    public function __construct(
        protected AiProviderManager $providerManager,
        protected AiQuotaManager $quotaManager,
        protected AiUsageTracker $usageTracker,
        protected AiCoinBillingServiceInterface $billingService
    ) {}

    /**
     * Coordinate a single AI request from validation/reservation through execution to terminal state.
     *
     * @param callable(array{request_id: string, actor_key_hash: string, telemetry_context: array<string, mixed>, mode: string, model: string}): array{ok: bool, data?: mixed, error_code?: ?string} $executor
     * @param (callable(array{billing_key: string, amount: int, feature: string, request_id: string, action: 'reserve'|'commit'|'refund'}): bool)|null $mockBillingDriver Optional test hook; NEVER interacts with WalletService DB
     * @param array<int, string> $models Optional chain: the first model with quota left is reserved and passed as `model`
     * @return array{
     *   ok: bool,
     *   state: AiRequestLifecycleState,
     *   request_id: string,
     *   mode: 'free'|'paid_mock'|'denied',
     *   reason: string,
     *   http_status: int,
     *   should_fallback: bool,
     *   remaining_free_today: int,
     *   quota_exhausted: bool,
     *   insufficient_coins: bool,
     *   required_coins: ?int,
     *   reservation_id: ?string,
     *   mock_billing_id: ?string,
     *   mock_billing_status: ?string,
     *   data: mixed
     * }
     */
    public function execute(
        string $feature,
        string $modelRole,
        ?User $user,
        ?string $ipAddress,
        callable $executor,
        ?string $requestId = null,
        ?string $idempotencyKey = null,
        ?callable $mockBillingDriver = null,
        array $models = []
    ): array {
        $resolvedRequestId = $this->normalizeRequestId($requestId);
        $actorHash = $this->quotaManager->buildActorKeyHash($user, $ipAddress);
        $remainingFree = $this->quotaManager->getRemainingFreeDailyQuota($feature, $user, $ipAddress);

        $this->persistLifecycleState($resolvedRequestId, AiRequestLifecycleState::PENDING, [
            'feature' => $feature,
            'actor_hash' => $actorHash,
        ]);

        if (! $this->providerManager->isFeatureEnabled($feature) || ! $this->providerManager->isProviderReady()) {
            $this->persistLifecycleState($resolvedRequestId, AiRequestLifecycleState::FAILED, ['reason' => 'AI_DISABLED']);

            return $this->deniedResponse(
                state: AiRequestLifecycleState::FAILED,
                requestId: $resolvedRequestId,
                reason: 'AI_DISABLED',
                httpStatus: $feature === 'search' ? 200 : 503,
                shouldFallback: $feature === 'search',
                remainingFreeToday: $remainingFree,
                quotaExhausted: false,
                insufficientCoins: false,
                requiredCoins: null
            );
        }

        try {
            $targetModel = $this->providerManager->resolveModel($modelRole, 'generateContent');
        } catch (Throwable $e) {
            $this->persistLifecycleState($resolvedRequestId, AiRequestLifecycleState::FAILED, ['reason' => 'AI_MODEL_BLOCKED']);

            return $this->deniedResponse(
                state: AiRequestLifecycleState::FAILED,
                requestId: $resolvedRequestId,
                reason: 'AI_MODEL_BLOCKED',
                httpStatus: $feature === 'search' ? 200 : 400,
                shouldFallback: $feature === 'search',
                remainingFreeToday: $remainingFree,
                quotaExhausted: false,
                insufficientCoins: false,
                requiredCoins: null
            );
        }

        $cleanIdemKey = $idempotencyKey !== null ? trim(substr($idempotencyKey, 0, 64)) : '';
        if ($cleanIdemKey === '') {
            $cleanIdemKey = null;
        }

        foreach ($models ?: [$targetModel] as $targetModel) {
            $reservation = $this->quotaManager->reserve($feature, $targetModel, $user, $ipAddress, $cleanIdemKey);
            // Only a limit of this model is worth trying another one for.
            if (! in_array($reservation['reason'], ['AI_CIRCUIT_OPEN', 'AI_GLOBAL_RPM_EXCEEDED', 'AI_GLOBAL_DAILY_CAP_EXCEEDED'], true)) {
                break;
            }
        }

        if (! $reservation['allowed']) {
            $reason = (string) ($reservation['reason'] ?? 'AI_DISABLED');
            $quotaExhausted = in_array($reason, ['AI_FREE_QUOTA_EXHAUSTED', 'AI_INSUFFICIENT_COINS'], true);
            $insufficientCoins = $reason === 'AI_INSUFFICIENT_COINS';
            $requiredCoins = $insufficientCoins ? $this->billingService->getApprovedPrice($feature) : null;
            $httpStatus = (int) ($reservation['http_status'] ?? ($insufficientCoins ? 402 : 429));

            $this->persistLifecycleState($resolvedRequestId, AiRequestLifecycleState::FAILED, [
                'reason' => $reason,
                'quota_exhausted' => $quotaExhausted,
                'insufficient_coins' => $insufficientCoins,
            ]);

            return $this->deniedResponse(
                state: AiRequestLifecycleState::FAILED,
                requestId: $resolvedRequestId,
                reason: $reason,
                httpStatus: $httpStatus,
                shouldFallback: (bool) ($reservation['should_fallback'] ?? ($feature === 'search')),
                remainingFreeToday: $this->quotaManager->getRemainingFreeDailyQuota($feature, $user, $ipAddress),
                quotaExhausted: $quotaExhausted,
                insufficientCoins: $insufficientCoins,
                requiredCoins: $requiredCoins
            );
        }

        $reservationId = (string) $reservation['reservation_id'];
        $quotaMode = (string) ($reservation['mode'] ?? 'free');
        $isPaidMock = $quotaMode === 'paid';
        $approvedPrice = $isPaidMock ? ($this->billingService->getApprovedPrice($feature) ?? 0) : null;
        $mockBillingId = null;
        $mockBillingStatus = null;

        $this->persistLifecycleState($resolvedRequestId, AiRequestLifecycleState::RESERVED, [
            'reservation_id' => $reservationId,
            'mode' => $isPaidMock ? 'paid_mock' : 'free',
        ]);

        // Mock Billing Reservation ONLY in Phase 0.7 (never writes real Wallet / CoinTransaction rows)
        if ($isPaidMock) {
            $mockBillingId = 'mock-bill-' . ($cleanIdemKey ? hash('sha256', "{$feature}:{$actorHash}:{$cleanIdemKey}") : (string) Str::uuid());
            $reservedOk = $this->reserveMockBilling(
                billingKey: $mockBillingId,
                amount: (int) $approvedPrice,
                feature: $feature,
                requestId: $resolvedRequestId,
                driver: $mockBillingDriver
            );

            if (! $reservedOk) {
                $this->quotaManager->release($reservationId);
                $this->persistLifecycleState($resolvedRequestId, AiRequestLifecycleState::RELEASED, [
                    'reason' => 'MOCK_BILLING_RESERVE_FAILED',
                    'mock_billing_id' => $mockBillingId,
                ]);

                return $this->deniedResponse(
                    state: AiRequestLifecycleState::RELEASED,
                    requestId: $resolvedRequestId,
                    reason: 'MOCK_BILLING_RESERVE_FAILED',
                    httpStatus: $feature === 'search' ? 200 : 402,
                    shouldFallback: $feature === 'search',
                    remainingFreeToday: 0,
                    quotaExhausted: true,
                    insufficientCoins: true,
                    requiredCoins: $approvedPrice,
                    reservationId: $reservationId,
                    mockBillingId: $mockBillingId,
                    mockBillingStatus: 'MOCK_FAILED'
                );
            }

            $mockBillingStatus = 'MOCK_RESERVED';
        }

        $this->persistLifecycleState($resolvedRequestId, AiRequestLifecycleState::PROCESSING, [
            'reservation_id' => $reservationId,
            'mock_billing_id' => $mockBillingId,
        ]);

        $actorContext = [
            'user_id' => $user?->id,
            'actor_type' => $user ? (string) $user->role : 'guest',
            'actor_key_hash' => $actorHash,
        ];

        $telemetryContext = array_merge($actorContext, [
            'request_id' => $resolvedRequestId,
        ]);

        try {
            $outcome = $this->usageTracker->runWithRequestId(
                $resolvedRequestId,
                fn () => $executor([
                    'request_id' => $resolvedRequestId,
                    'actor_key_hash' => $actorHash,
                    'telemetry_context' => $telemetryContext,
                    'mode' => $isPaidMock ? 'paid_mock' : 'free',
                    'model' => $targetModel,
                ]),
                $actorContext
            );

            $succeeded = is_array($outcome) && ! empty($outcome['ok']);
            $data = is_array($outcome) ? ($outcome['data'] ?? null) : null;
            $errorCode = is_array($outcome) ? ($outcome['error_code'] ?? null) : 'AI_INVALID_OUTCOME';
        } catch (Throwable $e) {
            $succeeded = false;
            $data = null;
            $errorCode = 'AI_EXECUTOR_EXCEPTION';
        }

        if ($succeeded) {
            $this->quotaManager->commit($reservationId);
            if ($isPaidMock && $mockBillingId !== null) {
                $mockBillingStatus = $this->commitMockBilling(
                    billingKey: $mockBillingId,
                    amount: (int) $approvedPrice,
                    feature: $feature,
                    requestId: $resolvedRequestId,
                    driver: $mockBillingDriver
                );
            }

            $this->persistLifecycleState($resolvedRequestId, AiRequestLifecycleState::SUCCEEDED, [
                'reservation_id' => $reservationId,
                'mock_billing_id' => $mockBillingId,
                'mock_billing_status' => $mockBillingStatus,
            ]);

            return [
                'ok' => true,
                'state' => AiRequestLifecycleState::SUCCEEDED,
                'request_id' => $resolvedRequestId,
                'mode' => $isPaidMock ? 'paid_mock' : 'free',
                'reason' => 'OK',
                'http_status' => 200,
                'should_fallback' => false,
                'remaining_free_today' => $this->quotaManager->getRemainingFreeDailyQuota($feature, $user, $ipAddress),
                'quota_exhausted' => $isPaidMock,
                'insufficient_coins' => false,
                'required_coins' => $approvedPrice,
                'reservation_id' => $reservationId,
                'mock_billing_id' => $mockBillingId,
                'mock_billing_status' => $mockBillingStatus,
                'data' => $data,
            ];
        }

        // Failure path: release quota once and mock-refund once (idempotent)
        $this->quotaManager->release($reservationId);
        $terminalState = AiRequestLifecycleState::RELEASED;

        if ($isPaidMock && $mockBillingId !== null) {
            $mockBillingStatus = $this->refundMockBilling(
                billingKey: $mockBillingId,
                amount: (int) $approvedPrice,
                feature: $feature,
                requestId: $resolvedRequestId,
                driver: $mockBillingDriver
            );
            $terminalState = AiRequestLifecycleState::REFUNDED;
        }

        $this->persistLifecycleState($resolvedRequestId, $terminalState, [
            'reservation_id' => $reservationId,
            'mock_billing_id' => $mockBillingId,
            'mock_billing_status' => $mockBillingStatus,
            'error_code' => $errorCode,
        ]);

        return [
            'ok' => false,
            'state' => $terminalState,
            'request_id' => $resolvedRequestId,
            'mode' => $isPaidMock ? 'paid_mock' : 'free',
            'reason' => (string) ($errorCode ?? 'AI_PROVIDER_FAILED'),
            'http_status' => $feature === 'search' ? 200 : 503,
            'should_fallback' => $feature === 'search',
            'remaining_free_today' => $this->quotaManager->getRemainingFreeDailyQuota($feature, $user, $ipAddress),
            'quota_exhausted' => $isPaidMock,
            'insufficient_coins' => false,
            'required_coins' => $approvedPrice,
            'reservation_id' => $reservationId,
            'mock_billing_id' => $mockBillingId,
            'mock_billing_status' => $mockBillingStatus,
            'data' => $data,
        ];
    }

    public function getLifecycleState(string $requestId): ?array
    {
        $record = Cache::get($this->stateKey($requestId));

        return is_array($record) ? $record : null;
    }

    public function getMockBillingRecord(string $billingKey): ?array
    {
        $record = Cache::get($this->mockBillingKey($billingKey));

        return is_array($record) ? $record : null;
    }

    protected function normalizeRequestId(?string $candidate): string
    {
        if ($candidate !== null && trim($candidate) !== '' && $this->usageTracker->isValidRequestId($candidate)) {
            return trim($candidate);
        }

        return $this->usageTracker->resolveRequestId(null);
    }

    protected function reserveMockBilling(string $billingKey, int $amount, string $feature, string $requestId, ?callable $driver): bool
    {
        $lock = Cache::lock("ai:mock_bill_lock:{$billingKey}", 5);
        if (! $lock->get()) {
            return false;
        }

        try {
            $existing = Cache::get($this->mockBillingKey($billingKey));
            if (is_array($existing)) {
                // Idempotent retry if already reserved, but prevent double charge
                return ($existing['status'] ?? null) === 'MOCK_RESERVED';
            }

            if ($driver !== null) {
                $ok = (bool) $driver([
                    'billing_key' => $billingKey,
                    'amount' => $amount,
                    'feature' => $feature,
                    'request_id' => $requestId,
                    'action' => 'reserve',
                ]);
                if (! $ok) {
                    return false;
                }
            }

            Cache::put($this->mockBillingKey($billingKey), [
                'status' => 'MOCK_RESERVED',
                'amount' => $amount,
                'feature' => $feature,
                'request_id' => $requestId,
                'commit_count' => 0,
                'refund_count' => 0,
                'reserved_at' => now()->toIso8601String(),
            ], self::STATE_TTL_SECONDS);

            return true;
        } finally {
            $lock->release();
        }
    }

    protected function commitMockBilling(string $billingKey, int $amount, string $feature, string $requestId, ?callable $driver): string
    {
        $lock = Cache::lock("ai:mock_bill_lock:{$billingKey}", 5);
        if (! $lock->get()) {
            return 'MOCK_COMMIT_LOCKED';
        }

        try {
            $record = Cache::get($this->mockBillingKey($billingKey));
            if (! is_array($record) || ($record['status'] ?? null) !== 'MOCK_RESERVED') {
                return (string) ($record['status'] ?? 'MOCK_UNKNOWN');
            }

            if ($driver !== null) {
                $driver([
                    'billing_key' => $billingKey,
                    'amount' => $amount,
                    'feature' => $feature,
                    'request_id' => $requestId,
                    'action' => 'commit',
                ]);
            }

            $record['status'] = 'MOCK_COMMITTED';
            $record['commit_count'] = ((int) ($record['commit_count'] ?? 0)) + 1;
            $record['committed_at'] = now()->toIso8601String();
            Cache::put($this->mockBillingKey($billingKey), $record, self::STATE_TTL_SECONDS);

            return 'MOCK_COMMITTED';
        } finally {
            $lock->release();
        }
    }

    protected function refundMockBilling(string $billingKey, int $amount, string $feature, string $requestId, ?callable $driver): string
    {
        $lock = Cache::lock("ai:mock_bill_lock:{$billingKey}", 5);
        if (! $lock->get()) {
            return 'MOCK_REFUND_LOCKED';
        }

        try {
            $record = Cache::get($this->mockBillingKey($billingKey));
            if (! is_array($record) || ($record['status'] ?? null) !== 'MOCK_RESERVED') {
                return (string) ($record['status'] ?? 'MOCK_UNKNOWN');
            }

            if ($driver !== null) {
                $driver([
                    'billing_key' => $billingKey,
                    'amount' => $amount,
                    'feature' => $feature,
                    'request_id' => $requestId,
                    'action' => 'refund',
                ]);
            }

            $record['status'] = 'MOCK_REFUNDED';
            $record['refund_count'] = ((int) ($record['refund_count'] ?? 0)) + 1;
            $record['refunded_at'] = now()->toIso8601String();
            Cache::put($this->mockBillingKey($billingKey), $record, self::STATE_TTL_SECONDS);

            return 'MOCK_REFUNDED';
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function persistLifecycleState(string $requestId, AiRequestLifecycleState $state, array $context = []): void
    {
        $existing = Cache::get($this->stateKey($requestId));
        $history = is_array($existing['history'] ?? null) ? $existing['history'] : [];
        $history[] = [
            'state' => $state->value,
            'at' => now()->toIso8601String(),
        ];

        Cache::put($this->stateKey($requestId), array_merge($existing ?? [], $context, [
            'request_id' => $requestId,
            'state' => $state->value,
            'history' => $history,
        ]), self::STATE_TTL_SECONDS);
    }

    protected function stateKey(string $requestId): string
    {
        return "ai:coord_state:{$requestId}";
    }

    protected function mockBillingKey(string $billingKey): string
    {
        return "ai:mock_billing:{$billingKey}";
    }

    /**
     * @return array<string, mixed>
     */
    protected function deniedResponse(
        AiRequestLifecycleState $state,
        string $requestId,
        string $reason,
        int $httpStatus,
        bool $shouldFallback,
        int $remainingFreeToday,
        bool $quotaExhausted,
        bool $insufficientCoins,
        ?int $requiredCoins,
        ?string $reservationId = null,
        ?string $mockBillingId = null,
        ?string $mockBillingStatus = null
    ): array {
        return [
            'ok' => false,
            'state' => $state,
            'request_id' => $requestId,
            'mode' => 'denied',
            'reason' => $reason,
            'http_status' => $httpStatus,
            'should_fallback' => $shouldFallback,
            'remaining_free_today' => $remainingFreeToday,
            'quota_exhausted' => $quotaExhausted,
            'insufficient_coins' => $insufficientCoins,
            'required_coins' => $requiredCoins,
            'reservation_id' => $reservationId,
            'mock_billing_id' => $mockBillingId,
            'mock_billing_status' => $mockBillingStatus,
            'data' => null,
        ];
    }
}
