<?php

namespace App\Jobs;

use App\Exceptions\NonRetryableEmbeddingException;
use App\Exceptions\TransientEmbeddingException;
use App\Models\Comic;
use App\Services\AI\AiJobOrchestrator;
use App\Services\AI\AiProviderManager;
use App\Services\AI\AiUsageTracker;
use App\Services\Contracts\EmbeddingServiceInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GenerateComicEmbeddingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $comicId;
    public ?string $requestId = null;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public int $tries = 3;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public int $timeout = 30;

    /**
     * Create a new job instance.
     */
    public function __construct(int $comicId, ?string $requestId = null)
    {
        $this->comicId = $comicId;
        $cleanRequestId = is_string($requestId) ? trim($requestId) : '';
        $this->requestId = $cleanRequestId !== '' ? $cleanRequestId : (string) Str::uuid();
        $this->queue = (string) config('ai.orchestrator.queues.low', 'ai-low');
    }

    /**
     * Calculate the number of seconds to wait before retrying the job.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [15, 60, 180];
    }

    /**
     * Execute the job.
     */
    public function handle(
        EmbeddingServiceInterface $embeddingService,
        ?AiJobOrchestrator $orchestrator = null,
        ?AiProviderManager $providerManager = null,
        ?AiUsageTracker $usageTracker = null
    ): void {
        $orchestrator ??= app(AiJobOrchestrator::class);
        $providerManager ??= app(AiProviderManager::class);
        $usageTracker ??= app(AiUsageTracker::class);
        $embeddingModel = (string) config('ai.gemini.embedding_model', 'gemini-embedding-001');

        // 1. Fetch comic: strictly approved
        $comic = Comic::with(['genres', 'tags'])
            ->where('id', $this->comicId)
            ->where('approval_status', 'approved')
            ->first();

        if (! $comic) {
            Log::info("GenerateComicEmbeddingJob: Comic {$this->comicId} not found or not approved. Skipping.");
            return;
        }

        // 2. Check if AI embedding is enabled per CAI-002F and config/ai.php (AI_ENABLED & AI_SEARCH_ENABLED)
        if (! $providerManager->isFeatureEnabled('search')) {
            Log::info("GenerateComicEmbeddingJob: AI embedding is disabled by configuration (ai.enabled / ai.features.search). Skipping.");
            return;
        }

        $gate = $orchestrator->canDispatchOrRun('search', $embeddingModel);
        if (! $gate['can_run']) {
            if ($gate['release_seconds'] > 0) {
                Log::warning("GenerateComicEmbeddingJob: Orchestrator deferred Comic {$this->comicId} ({$gate['reason']}). Releasing {$gate['release_seconds']}s.");
                $this->release($gate['release_seconds']);
                return;
            }
            Log::info("GenerateComicEmbeddingJob: Skipping Comic {$this->comicId} ({$gate['reason']}).");
            return;
        }

        // 3. Build corpus from approved data ONLY (never pending_changes)
        $corpus = $this->buildCorpus($comic);
        if (empty(trim($corpus))) {
            Log::info("GenerateComicEmbeddingJob: Comic {$this->comicId} has empty corpus. Skipping.");
            return;
        }

        // 4. Compute SHA-256 hash from the exact corpus to be embedded
        $hash = hash('sha256', $corpus);

        // 5. Idempotency check: if embedding exists and hash matches, skip
        if ($comic->embedding_hash === $hash && ! empty($comic->embedding)) {
            Log::info("GenerateComicEmbeddingJob: Comic {$this->comicId} embedding is already up to date. Skipping.");
            return;
        }

        // 6. Concurrency lock to prevent duplicate concurrent executions for same comic
        $lock = Cache::lock("comic_embedding_{$this->comicId}", 60);
        if (! $lock->get()) {
            Log::warning("GenerateComicEmbeddingJob: Lock already held for Comic {$this->comicId}. Releasing back to queue.");
            $this->release(10);
            return;
        }

        $concurrencySlot = null;
        $quotaReservationId = null;

        try {
            $concurrencySlot = $orchestrator->acquireConcurrencySlot('embedding', 60);
            if ($concurrencySlot === null) {
                Log::info("GenerateComicEmbeddingJob: Max concurrent embedding slots busy for Comic {$this->comicId}. Releasing 10s.");
                $this->release(10);
                return;
            }

            $pacingDelay = $orchestrator->reservePacingDelaySeconds($embeddingModel);
            if ($pacingDelay > 0) {
                Log::info("GenerateComicEmbeddingJob: Pacing delay {$pacingDelay}s for Comic {$this->comicId}.");
                $this->release($pacingDelay);
                return;
            }

            $quotaDecision = $orchestrator->reserveJobQuota($embeddingModel);
            if (! $quotaDecision['allowed']) {
                Log::warning("GenerateComicEmbeddingJob: Global model quota blocked for Comic {$this->comicId} ({$quotaDecision['reason']}). Releasing 15s.");
                $this->release(15);
                return;
            }
            $quotaReservationId = $quotaDecision['reservation_id'];

            $correlationId = $usageTracker->resolveRequestId($this->requestId);
            $this->requestId = $correlationId;

            // 7. Call embedding service within unified AI correlation request_id scope
            $vector = $usageTracker->runWithRequestId($correlationId, fn () => $embeddingService->embed($corpus));

            if ($vector === null) {
                $orchestrator->releaseJobQuota($quotaReservationId);
                Log::info("GenerateComicEmbeddingJob: Embedding service returned null (unconfigured/empty). Skipping update.");
                return;
            }

            // Upstream Gemini request succeeded -> lock in global quota consumption
            $orchestrator->commitJobQuota($quotaReservationId);

            // 8. Verify comic content did not change during in-flight API call
            $freshComic = Comic::with(['genres', 'tags'])
                ->where('id', $this->comicId)
                ->where('approval_status', 'approved')
                ->first();

            if (! $freshComic) {
                Log::warning("GenerateComicEmbeddingJob: Comic {$this->comicId} unapproved or deleted while embedding was in-flight. Discarding vector.");
                return;
            }

            $freshCorpus = $this->buildCorpus($freshComic);
            $freshHash = hash('sha256', $freshCorpus);

            if ($freshHash !== $hash) {
                Log::warning("GenerateComicEmbeddingJob: Comic {$this->comicId} content changed during API call. Discarding stale vector and dispatching new job.");
                self::dispatch($this->comicId, $correlationId);
                return;
            }

            // 9. Atomic update: save vector and hash together
            $freshComic->embedding = $vector;
            $freshComic->embedding_hash = $hash;
            $freshComic->save();

            Log::info("GenerateComicEmbeddingJob: Successfully updated embedding for Comic {$this->comicId}.");
        } catch (TransientEmbeddingException $e) {
            // Failed upstream call still attempted Google API -> count toward global daily/RPM cap so retries cannot exceed upstream limits
            if ($quotaReservationId !== null) {
                $orchestrator->commitJobQuota($quotaReservationId);
            }
            Log::warning("GenerateComicEmbeddingJob: Transient error for Comic {$this->comicId} (attempt {$this->attempts()}): {$e->getMessage()}");
            throw $e;
        } catch (NonRetryableEmbeddingException $e) {
            if ($quotaReservationId !== null) {
                $orchestrator->commitJobQuota($quotaReservationId);
            }
            Log::error("GenerateComicEmbeddingJob: Permanent error for Comic {$this->comicId}: {$e->getMessage()}. Failing job.");
            $this->fail($e);
        } finally {
            $concurrencySlot?->release();
            $lock->release();
        }
    }

    /**
     * Build corpus text strictly from approved comic data.
     */
    public function buildCorpus(Comic $comic): string
    {
        $genres = $comic->genres ? $comic->genres->pluck('name')->filter()->implode(', ') : '';
        $tags = $comic->tags ? $comic->tags->pluck('name')->filter()->implode(', ') : '';

        $parts = [
            "Tiêu đề: {$comic->title}",
            ! empty($comic->alternative_titles) ? "Tên khác: {$comic->alternative_titles}" : null,
            "Tác giả: {$comic->author_name}",
            ! empty($genres) ? "Thể loại: {$genres}" : null,
            ! empty($tags) ? "Đặc điểm: {$tags}" : null,
            ! empty($comic->description) ? "Cốt truyện: {$comic->description}" : null,
            ! empty($comic->ai_summary) ? "Bối cảnh & sự kiện: {$comic->ai_summary}" : null,
        ];

        return implode("\n", array_filter($parts));
    }
}
