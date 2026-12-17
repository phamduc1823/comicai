<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\AiClientInterface;
use App\Services\AI\DTO\AiRequestOptions;
use App\Services\AI\DTO\AiResponse;
use App\Services\AI\Exceptions\AiNonRetryableException;
use App\Services\AI\Exceptions\AiProviderReasonException;
use App\Services\AI\Exceptions\AiTransientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiClient implements AiClientInterface
{
    protected ?string $apiKeyOverride;
    protected ?string $baseUrlOverride;

    public function __construct(
        protected AiUsageTracker $usageTracker,
        ?string $apiKey = null,
        ?string $baseUrl = null
    ) {
        $this->apiKeyOverride = $apiKey;
        $this->baseUrlOverride = $baseUrl !== null ? rtrim($baseUrl, '/') : null;
    }

    protected function resolveApiKey(): ?string
    {
        return $this->apiKeyOverride ?? config('ai.gemini.api_key');
    }

    protected function resolveBaseUrl(): string
    {
        return rtrim($this->baseUrlOverride ?? (string) config('ai.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
    }

    public function isConfigured(): bool
    {
        $apiKey = $this->resolveApiKey();

        return is_string($apiKey) && trim($apiKey) !== '';
    }

    /**
     * Create an isolated copy with overridden credentials/endpoint (for unit tests/custom configs).
     */
    public function withConfig(?string $apiKey = null, ?string $baseUrl = null): self
    {
        return new self(
            $this->usageTracker,
            $apiKey ?? $this->apiKeyOverride,
            $baseUrl ?? $this->baseUrlOverride
        );
    }

    public function generateContent(AiRequestOptions $options): AiResponse
    {
        if (! $this->isConfigured()) {
            throw new AiNonRetryableException('Gemini API key chưa được cấu hình.', 403, 'AI_KEY_MISSING');
        }

        $this->assertCircuitClosed($options->model);

        $url = "{$this->resolveBaseUrl()}/models/{$options->model}:generateContent";
        $payload = $this->buildGeneratePayload($options);
        $requestId = $this->usageTracker->resolveRequestId($options->requestId ?? ($options->telemetryContext['request_id'] ?? null));
        $telemetryContext = array_merge($options->telemetryContext, ['request_id' => $requestId]);

        $attempt = 0;
        $maxAttempts = 1 + max(0, $options->maxRetries);

        while (true) {
            $attempt++;
            $start = microtime(true);

            try {
                $response = $this->makeHttpRequest($options->timeoutSeconds)->post($url, $payload);
                $latencyMs = (int) round((microtime(true) - $start) * 1000);

                if ($response->successful()) {
                    $this->resetCircuitBreaker($options->model);

                    $raw = $response->json() ?? [];
                    $candidates = data_get($raw, 'candidates');
                    $promptBlockReason = data_get($raw, 'promptFeedback.blockReason');
                    $finishReason = data_get($raw, 'candidates.0.finishReason');
                    $usageMetadata = is_array(data_get($raw, 'usageMetadata')) ? data_get($raw, 'usageMetadata') : [];

                    if (is_string($promptBlockReason) && $promptBlockReason !== '') {
                        $this->recordFailureTelemetry(
                            $options->taskType,
                            $options->promptVersion,
                            $options->model,
                            $latencyMs,
                            $response->status(),
                            'AI_SAFETY_BLOCKED',
                            $telemetryContext
                        );

                        throw new AiProviderReasonException(
                            $promptBlockReason,
                            "Gemini chặn prompt đầu vào ({$promptBlockReason}).",
                            422,
                            'AI_SAFETY_BLOCKED'
                        );
                    }

                    if (! is_array($candidates) || count($candidates) === 0) {
                        $this->recordFailureTelemetry(
                            $options->taskType,
                            $options->promptVersion,
                            $options->model,
                            $latencyMs,
                            $response->status(),
                            'AI_EMPTY_CANDIDATES',
                            $telemetryContext
                        );

                        throw new AiNonRetryableException(
                            'Gemini không trả về candidate hợp lệ.',
                            422,
                            'AI_EMPTY_CANDIDATES'
                        );
                    }

                    if (is_string($finishReason) && in_array($finishReason, ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII'], true)) {
                        $this->recordFailureTelemetry(
                            $options->taskType,
                            $options->promptVersion,
                            $options->model,
                            $latencyMs,
                            $response->status(),
                            'AI_SAFETY_BLOCKED',
                            $telemetryContext
                        );

                        throw new AiProviderReasonException(
                            $finishReason,
                            "Gemini chặn phản hồi đầu ra ({$finishReason}).",
                            422,
                            'AI_SAFETY_BLOCKED'
                        );
                    }

                    // Some models put their thinking in a first part: the answer is the first other one.
                    $text = collect((array) data_get($raw, 'candidates.0.content.parts', []))
                        ->first(fn ($part) => empty($part['thought']) && isset($part['text']))['text'] ?? null;

                    $decodedJson = null;
                    if ($options->responseMimeType === 'application/json' && is_string($text)) {
                        $decodedJson = $this->decodeJsonText($text);
                        if ($decodedJson === null && $finishReason === 'MAX_TOKENS') {
                            $this->recordFailureTelemetry(
                                $options->taskType,
                                $options->promptVersion,
                                $options->model,
                                $latencyMs,
                                $response->status(),
                                'AI_MAX_TOKENS_TRUNCATED',
                                $telemetryContext
                            );

                            throw new AiNonRetryableException(
                                'Phản hồi JSON bị cắt ngắn do vượt giới hạn maxOutputTokens.',
                                422,
                                'AI_MAX_TOKENS_TRUNCATED'
                            );
                        }
                    }

                    $this->usageTracker->record(array_merge($telemetryContext, [
                        'task_type' => $options->taskType,
                        'prompt_version' => $options->promptVersion,
                        'provider' => 'gemini',
                        'model' => $options->model,
                        'usage_metadata' => $usageMetadata,
                        'latency_ms' => $latencyMs,
                        'http_status' => $response->status(),
                        'status' => 'success',
                    ]));

                    return new AiResponse(
                        text: is_string($text) ? $text : null,
                        json: $decodedJson,
                        usageMetadata: $this->usageTracker->extractUsageMetadata($usageMetadata),
                        finishReason: is_string($finishReason) ? $finishReason : null,
                        latencyMs: $latencyMs,
                        httpStatus: $response->status(),
                        model: $options->model,
                        raw: is_array($raw) ? $raw : [],
                        requestId: $requestId
                    );
                }

                $this->handleErrorResponse($response, $options->model, $options->taskType, $options->promptVersion, $latencyMs, $telemetryContext);
            } catch (AiTransientException $e) {
                if ($attempt < $maxAttempts) {
                    usleep($this->computeRetryDelayMs($attempt, $e->retryAfterSeconds) * 1000);
                    continue;
                }
                throw $e;
            } catch (AiNonRetryableException $e) {
                throw $e;
            } catch (Throwable $e) {
                $latencyMs = (int) round((microtime(true) - $start) * 1000);
                $safeMessage = $this->sanitizeSecret($e->getMessage());

                $this->recordFailureTelemetry(
                    taskType: $options->taskType,
                    promptVersion: $options->promptVersion,
                    model: $options->model,
                    latencyMs: $latencyMs,
                    httpStatus: null,
                    errorCode: 'AI_CONNECTION_ERROR',
                    telemetryContext: $telemetryContext
                );

                Log::warning('Gemini API connection/timeout failure', [
                    'task_type' => $options->taskType,
                    'model' => $options->model,
                    'error_type' => get_class($e),
                    'error_message' => $safeMessage,
                ]);

                $exception = new AiTransientException(
                    'Gemini API connection or timeout failure: ' . $safeMessage,
                    null,
                    'AI_CONNECTION_ERROR',
                    null,
                    $e
                );

                if ($attempt < $maxAttempts) {
                    usleep($this->computeRetryDelayMs($attempt, null) * 1000);
                    continue;
                }

                throw $exception;
            }
        }
    }

    /**
     * @param array<string, mixed> $telemetryContext
     * @return array<int, float>
     */
    public function embedContent(
        string $text,
        string $model,
        int $dimensions = 768,
        int $timeoutSeconds = 8,
        array $telemetryContext = [],
        int $maxRetries = 0
    ): array {
        if (! $this->isConfigured()) {
            throw new AiNonRetryableException('Gemini API key chưa được cấu hình.', 403, 'AI_KEY_MISSING');
        }

        $this->assertCircuitClosed($model);

        $url = "{$this->resolveBaseUrl()}/models/{$model}:embedContent";
        $requestId = $this->usageTracker->resolveRequestId($telemetryContext['request_id'] ?? null);
        $scopedTelemetryContext = array_merge($telemetryContext, ['request_id' => $requestId]);

        $attempt = 0;
        $maxAttempts = 1 + min(3, max(0, $maxRetries));

        while (true) {
            $attempt++;
            $start = microtime(true);

            try {
                $response = $this->makeHttpRequest($timeoutSeconds)->post($url, [
                    'model' => "models/{$model}",
                    'content' => [
                        'parts' => [
                            ['text' => $text],
                        ],
                    ],
                    'outputDimensionality' => $dimensions,
                ]);

                $latencyMs = (int) round((microtime(true) - $start) * 1000);

                if ($response->successful()) {
                    $this->resetCircuitBreaker($model);
                    $rawValues = $response->json('embedding.values');
                    $usageMetadata = is_array($response->json('usageMetadata')) ? $response->json('usageMetadata') : [];

                    $this->usageTracker->record(array_merge($scopedTelemetryContext, [
                        'task_type' => (string) ($scopedTelemetryContext['task_type'] ?? 'embedding'),
                        'provider' => 'gemini',
                        'model' => $model,
                        'usage_metadata' => $usageMetadata,
                        'latency_ms' => $latencyMs,
                        'http_status' => $response->status(),
                        'status' => 'success',
                    ]));

                    return is_array($rawValues) ? $rawValues : [];
                }

                $this->handleErrorResponse(
                    $response,
                    $model,
                    (string) ($scopedTelemetryContext['task_type'] ?? 'embedding'),
                    null,
                    $latencyMs,
                    $scopedTelemetryContext
                );
            } catch (AiTransientException $e) {
                if ($attempt < $maxAttempts) {
                    usleep($this->computeRetryDelayMs($attempt, $e->retryAfterSeconds) * 1000);
                    continue;
                }
                throw $e;
            } catch (AiNonRetryableException $e) {
                throw $e;
            } catch (Throwable $e) {
                $latencyMs = (int) round((microtime(true) - $start) * 1000);
                $safeMessage = $this->sanitizeSecret($e->getMessage());

                $this->recordFailureTelemetry(
                    taskType: (string) ($scopedTelemetryContext['task_type'] ?? 'embedding'),
                    promptVersion: null,
                    model: $model,
                    latencyMs: $latencyMs,
                    httpStatus: null,
                    errorCode: 'AI_CONNECTION_ERROR',
                    telemetryContext: $scopedTelemetryContext
                );

                Log::warning('Gemini Embedding connection/timeout failure', [
                    'model' => $model,
                    'error_type' => get_class($e),
                    'error_message' => $safeMessage,
                ]);

                $exception = new AiTransientException('Gemini Embedding API connection or timeout failure: ' . $safeMessage, null, 'AI_CONNECTION_ERROR', null, $e);
                if ($attempt < $maxAttempts) {
                    usleep($this->computeRetryDelayMs($attempt, null) * 1000);
                    continue;
                }

                throw $exception;
            }
        }
    }

    protected function computeRetryDelayMs(int $attempt, ?int $retryAfterSeconds): int
    {
        if ($retryAfterSeconds !== null && $retryAfterSeconds > 0) {
            return min(2000, $retryAfterSeconds * 250 * $attempt);
        }

        $baseMs = min(4000, 250 * (2 ** max(0, $attempt - 1)));
        $jitterMs = random_int(0, 75);

        return min(4075, $baseMs + $jitterMs);
    }

    public function sanitizeSecret(string $text): string
    {
        $sanitized = preg_replace('/key=[a-zA-Z0-9_\-]+/i', 'key=[REDACTED]', $text) ?? $text;
        $sanitized = preg_replace('/AIza[0-9A-Za-z\-_]{10,}/', '[REDACTED_API_KEY]', $sanitized) ?? $sanitized;

        $apiKey = $this->resolveApiKey();
        if (is_string($apiKey) && $apiKey !== '') {
            $sanitized = str_replace($apiKey, '[REDACTED_API_KEY]', $sanitized);
        }

        return $sanitized;
    }

    public function isCircuitOpen(string $model): bool
    {
        return (bool) Cache::get($this->circuitOpenKey($model), false);
    }

    protected function makeHttpRequest(int $timeoutSeconds): PendingRequest
    {
        $effectiveTimeout = max(1, min(60, $timeoutSeconds));
        $client = Http::timeout($effectiveTimeout)->withHeaders([
            'Content-Type' => 'application/json',
            'x-goog-api-key' => (string) $this->resolveApiKey(),
        ]);

        // Strict TLS verification in production/staging; only allow disabling explicitly in local/testing
        $verifySsl = config('ai.gemini.verify_ssl', true);
        if ($verifySsl === false && app()->environment(['local', 'testing'])) {
            $client = $client->withoutVerifying();
        }

        return $client;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildGeneratePayload(AiRequestOptions $options): array
    {
        $payload = [
            'contents' => [
                [
                    'parts' => $options->parts,
                ],
            ],
        ];

        if ($options->systemInstruction !== null && trim($options->systemInstruction) !== '') {
            $payload['systemInstruction'] = [
                'parts' => [
                    ['text' => $options->systemInstruction],
                ],
            ];
        }

        $generationConfig = [
            'maxOutputTokens' => max(1, $options->maxOutputTokens),
        ];

        if ($options->responseMimeType !== null) {
            $generationConfig['responseMimeType'] = $options->responseMimeType;
        }

        if ($options->responseSchema !== null) {
            $generationConfig['responseSchema'] = $options->responseSchema;
        }

        $isGemini3Or4 = str_starts_with($options->model, 'gemini-3') || str_starts_with($options->model, 'gemini-4');
        if ($isGemini3Or4) {
            if ($options->thinkingLevel !== null) {
                $generationConfig['thinkingConfig'] = [
                    'thinkingLevel' => $options->thinkingLevel,
                ];
            }
        } elseif ($options->temperature !== null) {
            $generationConfig['temperature'] = $options->temperature;
        }

        $payload['generationConfig'] = $generationConfig;

        if ($options->safetySettings !== null) {
            $payload['safetySettings'] = $options->safetySettings;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $telemetryContext
     */
    protected function handleErrorResponse(
        Response $response,
        string $model,
        string $taskType,
        ?string $promptVersion,
        int $latencyMs,
        array $telemetryContext
    ): never {
        $status = $response->status();
        $retryAfterHeader = $response->header('Retry-After');
        $retryAfterSeconds = is_numeric($retryAfterHeader) ? max(1, min(3600, (int) $retryAfterHeader)) : null;

        if ($status === 429) {
            $this->recordCircuitFailure($model, 429);
            $this->recordFailureTelemetry($taskType, $promptVersion, $model, $latencyMs, $status, 'AI_RATE_LIMITED', $telemetryContext);

            Log::warning('Gemini API rate limit exceeded (HTTP 429)', [
                'task_type' => $taskType,
                'model' => $model,
                'retry_after_seconds' => $retryAfterSeconds,
            ]);

            throw new AiTransientException(
                'Gemini API rate limit exceeded (HTTP 429).',
                429,
                'AI_RATE_LIMITED',
                $retryAfterSeconds
            );
        }

        if ($status >= 500) {
            if ($status === 503) {
                $this->recordCircuitFailure($model, 503);
            }
            $this->recordFailureTelemetry($taskType, $promptVersion, $model, $latencyMs, $status, "AI_SERVER_ERROR_{$status}", $telemetryContext);

            Log::warning('Gemini API server error', [
                'task_type' => $taskType,
                'model' => $model,
                'status' => $status,
            ]);

            throw new AiTransientException(
                "Gemini API server error (HTTP {$status}).",
                $status,
                "AI_SERVER_ERROR_{$status}",
                $retryAfterSeconds
            );
        }

        // Permanent client errors (400, 403, 404, etc.)
        $errorCode = match ($status) {
            400 => 'AI_BAD_REQUEST',
            403 => 'AI_FORBIDDEN',
            404 => 'AI_MODEL_NOT_FOUND',
            default => "AI_CLIENT_ERROR_{$status}",
        };

        $this->recordFailureTelemetry($taskType, $promptVersion, $model, $latencyMs, $status, $errorCode, $telemetryContext);

        Log::warning('Gemini API client error', [
            'task_type' => $taskType,
            'model' => $model,
            'status' => $status,
            'error_code' => $errorCode,
        ]);

        // Google's machine-readable error reason, e.g. API_KEY_INVALID (sent with HTTP 400).
        throw new AiProviderReasonException(
            (string) collect((array) $response->json('error.details'))->pluck('reason')->first(fn ($reason) => is_string($reason)),
            "Gemini API client error (HTTP {$status}).",
            $status,
            $errorCode
        );
    }

    /**
     * @param array<string, mixed> $telemetryContext
     */
    protected function recordFailureTelemetry(
        string $taskType,
        ?string $promptVersion,
        string $model,
        int $latencyMs,
        ?int $httpStatus,
        string $errorCode,
        array $telemetryContext
    ): void {
        $this->usageTracker->record(array_merge($telemetryContext, [
            'task_type' => $taskType,
            'prompt_version' => $promptVersion,
            'provider' => 'gemini',
            'model' => $model,
            'latency_ms' => $latencyMs,
            'http_status' => $httpStatus,
            'status' => 'failed',
            'error_code' => $errorCode,
        ]));
    }

    protected function assertCircuitClosed(string $model): void
    {
        if ($this->isCircuitOpen($model)) {
            throw new AiTransientException(
                "Circuit breaker đang mở cho model '{$model}' do lỗi 429/503 liên tiếp.",
                503,
                'AI_CIRCUIT_OPEN',
                (int) config('ai.orchestrator.circuit_breaker.cooldown_seconds', 120)
            );
        }
    }

    protected function recordCircuitFailure(string $model, int $status): void
    {
        $cooldown = max(10, (int) config('ai.orchestrator.circuit_breaker.cooldown_seconds', 120));
        $threshold = $status === 429
            ? max(1, (int) config('ai.orchestrator.circuit_breaker.429_threshold', 3))
            : max(1, (int) config('ai.orchestrator.circuit_breaker.503_threshold', 5));

        $counterKey = "ai:cb_count:{$model}:{$status}";
        $count = (int) Cache::get($counterKey, 0) + 1;
        Cache::put($counterKey, $count, $cooldown);

        if ($count >= $threshold) {
            Cache::put($this->circuitOpenKey($model), true, $cooldown);
        }
    }

    protected function resetCircuitBreaker(string $model): void
    {
        Cache::forget($this->circuitOpenKey($model));
        Cache::forget("ai:cb_count:{$model}:429");
        Cache::forget("ai:cb_count:{$model}:503");
    }

    protected function circuitOpenKey(string $model): string
    {
        return "ai:cb_open:{$model}";
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function decodeJsonText(string $rawText): ?array
    {
        $cleaned = trim(preg_replace('/^```(?:json)?\s*|\s*```$/iu', '', trim($rawText)) ?? '');
        $decoded = json_decode($cleaned, true);

        return is_array($decoded) ? $decoded : null;
    }
}
