<?php

namespace App\Services;

use App\Exceptions\NonRetryableEmbeddingException;
use App\Exceptions\TransientEmbeddingException;
use App\Services\AI\AiProviderManager;
use App\Services\AI\AiUsageTracker;
use App\Services\AI\Exceptions\AiNonRetryableException;
use App\Services\AI\Exceptions\AiTransientException;
use App\Services\AI\GeminiClient;
use App\Services\Contracts\EmbeddingServiceInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiEmbeddingService implements EmbeddingServiceInterface
{
    protected ?string $apiKeyOverride;
    protected string $model;
    protected int $defaultDimensions;
    protected int $timeout;
    protected ?string $baseUrlOverride;

    public function __construct(
        ?string $apiKey = null,
        ?string $model = null,
        ?int $defaultDimensions = null,
        ?int $timeout = null,
        ?string $baseUrl = null,
        protected ?GeminiClient $geminiClient = null,
        protected ?AiProviderManager $providerManager = null,
        protected ?AiUsageTracker $usageTracker = null
    ) {
        $this->apiKeyOverride = $apiKey;
        $this->model = $model ?? (string) config('ai.gemini.embedding_model', 'gemini-embedding-001');
        $this->defaultDimensions = $defaultDimensions ?? (int) config('ai.gemini.embedding_dimensions', 768);
        $this->timeout = $timeout ?? (int) config('ai.gemini.timeout', 8);
        $this->baseUrlOverride = $baseUrl ? rtrim($baseUrl, '/') : null;
    }

    /**
     * Check if Gemini API credentials and model are configured.
     */
    public function isConfigured(): bool
    {
        return $this->resolveClient()->isConfigured();
    }

    /**
     * Generate an L2-normalized vector embedding for a given text.
     *
     * @return array<int, float>|null L2-normalized vector or null if unconfigured/empty
     *
     * @throws TransientEmbeddingException
     * @throws NonRetryableEmbeddingException
     */
    public function embed(string $text, ?int $dimensions = null): ?array
    {
        $normalizedText = trim($text);

        if (mb_strlen($normalizedText) === 0) {
            return null;
        }

        $client = $this->resolveClient();

        if (! $client->isConfigured()) {
            Log::info('Gemini embedding generation skipped: API key is not configured.');
            return null;
        }

        $targetDimensions = $dimensions ?? $this->defaultDimensions;
        $effectiveTimeout = max(1, min(8, $this->timeout)); // Cap at 8s per CAI-002F

        try {
            ($this->providerManager ?? app(AiProviderManager::class))->assertModelAllowed($this->model, 'embedContent');

            $tracker = $this->usageTracker ?? app(AiUsageTracker::class);
            $scopedActor = $tracker->getCurrentActorContext();
            $telemetryContext = array_merge([
                'task_type' => 'embedding',
                'actor_type' => 'system_job',
            ], $scopedActor);

            $rawValues = $client->embedContent(
                text: $normalizedText,
                model: $this->model,
                dimensions: $targetDimensions,
                timeoutSeconds: $effectiveTimeout,
                telemetryContext: $telemetryContext
            );

            return $this->validateAndNormalizeVector($rawValues, $targetDimensions);
        } catch (AiTransientException $e) {
            throw new TransientEmbeddingException($e->getMessage(), 0, $e);
        } catch (AiNonRetryableException $e) {
            throw new NonRetryableEmbeddingException($e->getMessage(), 0, $e);
        } catch (TransientEmbeddingException | NonRetryableEmbeddingException $e) {
            throw $e;
        } catch (Throwable $e) {
            $sanitizedMessage = $client->sanitizeSecret($e->getMessage());
            throw new TransientEmbeddingException('Gemini Embedding API connection or timeout failure: ' . $sanitizedMessage, 0, $e);
        }
    }

    protected function resolveClient(): GeminiClient
    {
        $client = $this->geminiClient ?? app(GeminiClient::class);

        if ($this->apiKeyOverride !== null || $this->baseUrlOverride !== null) {
            return $client->withConfig($this->apiKeyOverride, $this->baseUrlOverride);
        }

        return $client;
    }

    /**
     * Validate raw vector values and perform L2 normalization.
     *
     * @return array<int, float>
     *
     * @throws NonRetryableEmbeddingException
     */
    public function validateAndNormalizeVector(mixed $rawValues, int $expectedDimensions): array
    {
        if (! is_array($rawValues)) {
            throw new NonRetryableEmbeddingException('Gemini Embedding API response missing embedding.values array.');
        }

        $actualCount = count($rawValues);
        if ($actualCount !== $expectedDimensions) {
            throw new NonRetryableEmbeddingException("Vector dimension mismatch: expected {$expectedDimensions}, received {$actualCount}.");
        }

        $sumSquares = 0.0;
        foreach ($rawValues as $val) {
            if (! is_numeric($val)) {
                throw new NonRetryableEmbeddingException('Vector contains non-numeric element.');
            }
            $floatVal = (float) $val;
            if (is_nan($floatVal) || is_infinite($floatVal)) {
                throw new NonRetryableEmbeddingException('Vector contains NaN or Infinite value.');
            }
            $sumSquares += $floatVal * $floatVal;
        }

        $norm = sqrt($sumSquares);
        if ($norm <= 1e-9 || is_nan($norm) || is_infinite($norm)) {
            throw new NonRetryableEmbeddingException('Vector Euclidean norm is zero or degenerate.');
        }

        $normalized = [];
        foreach ($rawValues as $val) {
            $normalized[] = (float) (((float) $val) / $norm);
        }

        return $normalized;
    }
}
