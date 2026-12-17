<?php

namespace App\Services;

use App\Services\AI\AiModelChain;
use App\Services\AI\AiProviderManager;
use App\Services\AI\AiQuotaManager;
use App\Services\AI\DTO\AiRequestOptions;
use App\Services\AI\PromptManager;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiQueryUnderstandingService
{
    protected ?string $apiKeyOverride;
    protected ?string $modelOverride;
    protected int $timeout;
    protected ?string $baseUrlOverride;

    public function __construct(
        ?string $apiKey = null,
        ?string $model = null,
        ?int $timeout = null,
        ?string $baseUrl = null,
        protected ?AiProviderManager $providerManager = null,
        protected ?PromptManager $promptManager = null
    ) {
        $this->apiKeyOverride = $apiKey;
        $this->modelOverride = $model;
        $this->timeout = $timeout ?? (int) config('ai.search.timeout', 5);
        $this->baseUrlOverride = $baseUrl ? rtrim($baseUrl, '/') : null;
    }

    /**
     * Check if Gemini API credentials and model are configured.
     */
    public function isConfigured(): bool
    {
        if ($this->apiKeyOverride !== null) {
            return trim($this->apiKeyOverride) !== '';
        }

        return $this->resolveProviderManager()->isProviderReady();
    }

    /**
     * Analyze a natural language Vietnamese query using Gemini to extract structured clues.
     *
     * @param string $query Natural language search query
     * @param array<string, mixed> $telemetryContext Optional actor/reference context
     * @return array<string, mixed>|null Structured clues or null if disabled/failed/timeout/unconfigured
     */
    public function understand(string $query, array $telemetryContext = []): ?array
    {
        return $this->understandDetailed($query, $telemetryContext)['clues'];
    }

    /**
     * Try each model in turn until one understands the query, and return explicit status so quota reservations can
     * distinguish upstream Gemini failures from post-Gemini processing.
     *
     * @param array<string, mixed> $telemetryContext
     * @param string|null $firstModel Model whose quota the caller already reserved
     * @return array{
     *   status: 'ok'|'invalid_input'|'disabled'|'upstream_error'|'invalid_response',
     *   clues: array<string, mixed>|null,
     *   error_code: ?string
     * }
     */
    public function understandDetailed(string $query, array $telemetryContext = [], ?string $firstModel = null): array
    {
        $normalizedQuery = trim($query);

        if (mb_strlen($normalizedQuery) < 2) {
            return [
                'status' => 'invalid_input',
                'clues' => null,
                'error_code' => 'QUERY_TOO_SHORT',
            ];
        }

        $providerManager = $this->resolveProviderManager();

        if (! $providerManager->isFeatureEnabled('search')) {
            Log::info('Gemini query understanding skipped: AI search feature is disabled.');

            return [
                'status' => 'disabled',
                'clues' => null,
                'error_code' => 'AI_DISABLED',
            ];
        }

        if (! $this->isConfigured()) {
            Log::info('Gemini query understanding skipped: API key is not configured.');

            return [
                'status' => 'disabled',
                'clues' => null,
                'error_code' => 'AI_KEY_MISSING',
            ];
        }

        if ($this->modelOverride !== null) {
            return $this->askModel($this->modelOverride, $normalizedQuery, $telemetryContext, $this->timeout)[0];
        }

        $chain = app(AiModelChain::class);
        $queue = array_values(array_diff($chain->models(), [$firstModel]));
        $slot = $firstModel !== null ? ['model' => $firstModel, 'reservation_id' => null] : $chain->next($queue);
        $deadline = microtime(true) + (int) config('ai.search.fallback_budget_seconds', 15);
        $result = ['status' => 'upstream_error', 'clues' => null, 'error_code' => 'AI_BUSY'];

        while ($slot !== null) {
            $timeout = (int) min($this->timeout, ceil($deadline - microtime(true)));
            [$result, $error] = $this->askModel($slot['model'], $normalizedQuery, $telemetryContext, $timeout);

            if ($result['status'] === 'ok') {
                app(AiQuotaManager::class)->commit($slot['reservation_id']);

                return $result;
            }

            app(AiQuotaManager::class)->release($slot['reservation_id']);
            if ($error !== null) {
                if ($chain->isFinal($error)) {
                    return $result;
                }
                $chain->reportFailure($slot['model'], $error);
            }

            $slot = $deadline - microtime(true) >= 2 ? $chain->next($queue) : null;
        }

        return $result;
    }

    /**
     * Ask one model.
     *
     * @param array<string, mixed> $telemetryContext
     * @return array{0: array{status: string, clues: array<string, mixed>|null, error_code: ?string}, 1: ?Throwable}
     */
    private function askModel(string $model, string $normalizedQuery, array $telemetryContext, int $timeout): array
    {
        $providerManager = $this->resolveProviderManager();

        try {
            $promptSpec = $this->resolvePromptManager()->build('query_understanding', [
                'query' => $normalizedQuery,
            ]);

            $providerManager->assertModelAllowed($model, 'generateContent');

            $client = $providerManager->client();
            if (($this->apiKeyOverride !== null || $this->baseUrlOverride !== null) && method_exists($client, 'withConfig')) {
                $client = $client->withConfig($this->apiKeyOverride, $this->baseUrlOverride);
            }

            // Enforce real network socket timeout (max 8 seconds per CAI-002F)
            $effectiveTimeout = max(1, min(8, $timeout));

            $response = $client->generateContent(new AiRequestOptions(
                taskType: $promptSpec['task'],
                model: $model,
                parts: [
                    ['text' => $promptSpec['user_text']],
                ],
                systemInstruction: $promptSpec['system_instruction'],
                promptVersion: $promptSpec['version'],
                maxOutputTokens: $promptSpec['max_output_tokens'],
                responseMimeType: $promptSpec['response_mime_type'],
                responseSchema: $promptSpec['response_schema'],
                temperature: 0.1,
                thinkingLevel: $promptSpec['thinking_level'],
                timeoutSeconds: $effectiveTimeout,
                maxRetries: 0,
                telemetryContext: $telemetryContext,
                requestId: is_string($telemetryContext['request_id'] ?? null) ? $telemetryContext['request_id'] : null,
            ));

            if (! is_string($response->text) || trim($response->text) === '') {
                Log::warning('Gemini API returned empty text part');

                return [[
                    'status' => 'invalid_response',
                    'clues' => null,
                    'error_code' => 'AI_EMPTY_RESPONSE',
                ], null];
            }

            $parsed = $this->parseAndNormalizeResponse($response->text);
            if ($parsed === null) {
                return [[
                    'status' => 'invalid_response',
                    'clues' => null,
                    'error_code' => 'AI_INVALID_JSON',
                ], null];
            }

            return [[
                'status' => 'ok',
                'clues' => $parsed,
                'error_code' => null,
            ], null];
        } catch (Throwable $e) {
            $client = $providerManager->client();
            $sanitizedMessage = method_exists($client, 'sanitizeSecret')
                ? $client->sanitizeSecret($e->getMessage())
                : (preg_replace('/key=[a-zA-Z0-9_\-]+/', 'key=[REDACTED]', $e->getMessage()) ?? $e->getMessage());

            Log::warning('Gemini query understanding exception occurred', [
                'model' => $model,
                'error_type' => get_class($e),
                'error_message' => $sanitizedMessage,
                'query_length' => mb_strlen($normalizedQuery),
            ]);

            return [[
                'status' => 'upstream_error',
                'clues' => null,
                'error_code' => property_exists($e, 'errorCode') ? (string) $e->errorCode : 'AI_UPSTREAM_ERROR',
            ], $e];
        }
    }

    protected function resolveProviderManager(): AiProviderManager
    {
        return $this->providerManager ??= app(AiProviderManager::class);
    }

    protected function resolvePromptManager(): PromptManager
    {
        return $this->promptManager ??= app(PromptManager::class);
    }

    /**
     * Parse, validate, and normalize the raw JSON response from Gemini.
     *
     * @return array<string, mixed>|null
     */
    protected function parseAndNormalizeResponse(string $rawJson): ?array
    {
        $cleaned = trim(preg_replace('/^```(?:json)?\s*|\s*```$/iu', '', trim($rawJson)) ?? '');
        $data = json_decode($cleaned, true);

        if (! is_array($data)) {
            Log::warning('Failed to decode Gemini response as valid JSON');
            return null;
        }

        $series = isset($data['series']) && is_string($data['series']) ? trim($data['series']) : null;
        if ($series === '') {
            $series = null;
        }

        $characters = $this->normalizeStringArray($data['characters'] ?? []);
        $rememberedEvents = $this->normalizeStringArray($data['remembered_events'] ?? []);
        $opponentDescription = isset($data['opponent_description']) && is_string($data['opponent_description'])
            ? trim($data['opponent_description'])
            : null;
        if ($opponentDescription === '') {
            $opponentDescription = null;
        }

        $visualClues = $this->normalizeStringArray($data['visual_clues'] ?? []);
        $timeReference = isset($data['time_reference']) && is_string($data['time_reference'])
            ? trim($data['time_reference'])
            : null;
        if ($timeReference === '') {
            $timeReference = null;
        }

        $keywords = $this->normalizeStringArray($data['keywords'] ?? []);
        $searchIntent = isset($data['search_intent']) && is_string($data['search_intent'])
            ? trim($data['search_intent'])
            : 'comic_or_chapter';
        $uncertaintyNotes = $this->normalizeStringArray($data['uncertainty_notes'] ?? []);

        return [
            'series' => $series,
            'characters' => $characters,
            'remembered_events' => $rememberedEvents,
            'opponent_description' => $opponentDescription,
            'visual_clues' => $visualClues,
            'time_reference' => $timeReference,
            'keywords' => $keywords,
            'search_intent' => $searchIntent,
            'uncertainty_notes' => $uncertaintyNotes,
        ];
    }

    /**
     * Helper to guarantee an array of trimmed non-empty strings.
     *
     * @return array<int, string>
     */
    protected function normalizeStringArray(mixed $input): array
    {
        if (! is_array($input)) {
            if (is_string($input) && trim($input) !== '') {
                return [trim($input)];
            }
            return [];
        }

        $result = [];
        foreach ($input as $item) {
            if (is_string($item) && trim($item) !== '') {
                $result[] = trim($item);
            }
        }

        return array_values(array_unique($result));
    }
}
