<?php

namespace App\Services\AI;

use App\Models\AiUsageLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class AiUsageTracker
{
    protected ?string $scopedRequestId = null;

    /**
     * @var array<string, mixed>
     */
    protected array $scopedActorContext = [];

    public function isValidActorKeyHash(?string $hash): bool
    {
        if ($hash === null) {
            return true;
        }

        return (bool) preg_match('/^[a-f0-9]{64}$/i', $hash);
    }

    public function isValidRequestId(?string $requestId): bool
    {
        if ($requestId === null) {
            return true;
        }

        $trimmed = trim($requestId);
        if ($trimmed === '' || preg_match('/^AIza/i', $trimmed) || str_contains(strtolower($trimmed), 'key=')) {
            return false;
        }

        return (bool) preg_match('/^[a-zA-Z0-9._:-]{8,64}$/', $trimmed);
    }

    public function resolveRequestId(?string $explicitRequestId = null): string
    {
        if ($explicitRequestId !== null && trim($explicitRequestId) !== '') {
            $trimmed = trim($explicitRequestId);
            if (! $this->isValidRequestId($trimmed)) {
                throw new InvalidArgumentException('request_id không đúng định dạng correlation ID hợp lệ.');
            }

            return $trimmed;
        }

        if ($this->scopedRequestId !== null && $this->isValidRequestId($this->scopedRequestId)) {
            return $this->scopedRequestId;
        }

        return (string) Str::uuid();
    }

    public function getCurrentRequestId(): ?string
    {
        return $this->scopedRequestId;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCurrentActorContext(): array
    {
        return $this->scopedActorContext;
    }

    /**
     * Execute a callback within a correlation request_id scope and always restore the previous scope.
     *
     * @template T
     * @param callable(): T $callback
     * @param array<string, mixed> $actorContext
     * @return T
     */
    public function runWithRequestId(string $requestId, callable $callback, array $actorContext = []): mixed
    {
        $resolved = $this->resolveRequestId($requestId);
        $previousId = $this->scopedRequestId;
        $previousActor = $this->scopedActorContext;
        $this->scopedRequestId = $resolved;
        if ($actorContext !== []) {
            $this->scopedActorContext = $actorContext;
        }

        try {
            return $callback();
        } finally {
            $this->scopedRequestId = $previousId;
            $this->scopedActorContext = $previousActor;
        }
    }
    /**
     * Extract normalized token counts from Gemini usageMetadata payload.
     *
     * @param array<string, mixed>|null $rawMetadata
     * @return array{prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, cached_tokens: int, total_tokens: int}
     */
    public function extractUsageMetadata(?array $rawMetadata): array
    {
        $meta = $rawMetadata ?? [];

        $prompt = max(0, (int) ($meta['promptTokenCount'] ?? 0));
        $candidates = max(0, (int) ($meta['candidatesTokenCount'] ?? 0));
        $thoughts = max(0, (int) ($meta['thoughtsTokenCount'] ?? 0));
        $cached = max(0, (int) ($meta['cachedContentTokenCount'] ?? 0));
        $total = max(0, (int) ($meta['totalTokenCount'] ?? ($prompt + $candidates + $thoughts)));

        return [
            'prompt_tokens' => $prompt,
            'candidates_tokens' => $candidates,
            'thoughts_tokens' => $thoughts,
            'cached_tokens' => $cached,
            'total_tokens' => $total,
        ];
    }

    /**
     * Estimate USD cost based on reference provider pricing (telemetry only).
     *
     * @param array{prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, cached_tokens: int, total_tokens: int} $usage
     */
    public function estimateCostUsd(string $model, array $usage): float
    {
        $pricingMap = config('ai.gemini.reference_pricing_usd_per_1m', []);
        $pricing = is_array($pricingMap) ? ($pricingMap[$model] ?? null) : null;
        if (! is_array($pricing)) {
            return 0.0;
        }

        $inputRate = (float) ($pricing['input'] ?? 0.0);
        $outputRate = (float) ($pricing['output'] ?? 0.0);

        $billableOutputTokens = $usage['candidates_tokens'] + $usage['thoughts_tokens'];
        $inputCost = ($usage['prompt_tokens'] / 1_000_000) * $inputRate;
        $outputCost = ($billableOutputTokens / 1_000_000) * $outputRate;

        return round($inputCost + $outputCost, 8);
    }

    /**
     * Persist an immutable AI usage record without disrupting caller execution on storage errors.
     *
     * @param array<string, mixed> $attributes
     */
    public function record(array $attributes): ?AiUsageLog
    {
        try {
            if (! Schema::hasTable('ai_usage_logs')) {
                return null;
            }

            $actorKeyHash = $attributes['actor_key_hash'] ?? null;
            if ($actorKeyHash !== null && (! is_string($actorKeyHash) || ! $this->isValidActorKeyHash($actorKeyHash))) {
                throw new InvalidArgumentException('actor_key_hash không đúng định dạng SHA-256 hex 64 ký tự; từ chối lưu dữ liệu thô.');
            }

            $rawRequestId = $attributes['request_id'] ?? null;
            if ($rawRequestId !== null && ! is_string($rawRequestId)) {
                throw new InvalidArgumentException('request_id phải là chuỗi correlation ID hợp lệ.');
            }
            $requestId = $this->resolveRequestId($rawRequestId);

            $model = (string) ($attributes['model'] ?? 'unknown');
            $usage = $this->extractUsageMetadata($attributes['usage_metadata'] ?? null);
            $cost = $this->estimateCostUsd($model, $usage);

            $payload = [
                'user_id' => $attributes['user_id'] ?? ($this->scopedActorContext['user_id'] ?? null),
                'actor_type' => (string) ($attributes['actor_type'] ?? ($this->scopedActorContext['actor_type'] ?? (! empty($attributes['user_id']) ? 'user' : 'guest'))),
                'actor_key_hash' => $actorKeyHash !== null ? strtolower($actorKeyHash) : (isset($this->scopedActorContext['actor_key_hash']) ? strtolower((string) $this->scopedActorContext['actor_key_hash']) : null),
                'task_type' => (string) ($attributes['task_type'] ?? 'unknown'),
                'prompt_version' => $attributes['prompt_version'] ?? null,
                'provider' => (string) ($attributes['provider'] ?? 'gemini'),
                'model' => $model,
                'reference_type' => $attributes['reference_type'] ?? null,
                'reference_id' => $attributes['reference_id'] ?? null,
                'coin_transaction_id' => $attributes['coin_transaction_id'] ?? null,
                'prompt_tokens' => $usage['prompt_tokens'],
                'candidates_tokens' => $usage['candidates_tokens'],
                'thoughts_tokens' => $usage['thoughts_tokens'],
                'cached_tokens' => $usage['cached_tokens'],
                'total_tokens' => $usage['total_tokens'],
                'estimated_cost_usd' => $cost,
                'latency_ms' => max(0, (int) ($attributes['latency_ms'] ?? 0)),
                'http_status' => isset($attributes['http_status']) ? (int) $attributes['http_status'] : null,
                'status' => (string) ($attributes['status'] ?? 'success'),
                'error_code' => isset($attributes['error_code']) ? substr((string) $attributes['error_code'], 0, 50) : null,
                'created_at' => now(),
            ];

            if (Schema::hasColumn('ai_usage_logs', 'request_id')) {
                $payload['request_id'] = $requestId;
            }

            return AiUsageLog::create($payload);
        } catch (Throwable $e) {
            Log::warning('Failed to record AI usage log safely', [
                'error_type' => get_class($e),
                'task_type' => $attributes['task_type'] ?? null,
            ]);
            return null;
        }
    }
}
