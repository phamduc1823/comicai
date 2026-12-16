<?php

namespace Tests\Feature;

use App\Jobs\GenerateComicEmbeddingJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiStagingConfigAndQueueHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_ai_queue_routing_and_default_queue_isolation(): void
    {
        $job = new GenerateComicEmbeddingJob(123, 'req-queue-routing-1a11');

        $this->assertSame('ai-low', $job->queue);
        $this->assertSame('ai-high', config('ai.orchestrator.queues.high'));
        $this->assertSame('ai-default', config('ai.orchestrator.queues.default'));
        $this->assertSame('ai-low', config('ai.orchestrator.queues.low'));

        // Default business queue stays intact and separate from redis_ai
        $this->assertSame('default', config('queue.connections.redis.queue'));
        $this->assertSame('ai-default', config('queue.connections.redis_ai.queue'));
    }

    public function test_queue_timeout_and_retry_after_safety_margins(): void
    {
        $job = new GenerateComicEmbeddingJob(123);

        $redisRetryAfter = (int) config('queue.connections.redis.retry_after');
        $redisAiRetryAfter = (int) config('queue.connections.redis_ai.retry_after');
        $workerTimeout = (int) config('ai.orchestrator.worker_timeout');

        $this->assertGreaterThan($job->timeout, $workerTimeout);
        $this->assertGreaterThan($workerTimeout, $redisAiRetryAfter);
        $this->assertGreaterThan($workerTimeout, $redisRetryAfter);
        $this->assertGreaterThanOrEqual(150, $redisAiRetryAfter);
        $this->assertSame(90, $redisRetryAfter);
        $this->assertSame(60, $workerTimeout);
        $this->assertSame(30, $job->timeout);
        $this->assertSame(3, $job->tries);
        $this->assertSame([15, 60, 180], $job->backoff());
    }

    public function test_redis_client_dockerfile_extension_and_worker_parity(): void
    {
        $this->assertSame('phpredis', config('database.redis.client'));

        $dockerfile = file_get_contents(base_path('Dockerfile'));
        $this->assertIsString($dockerfile);
        $this->assertStringContainsString('FROM php:8.4-fpm-alpine', $dockerfile);
        $this->assertStringNotContainsString('FROM php:8.3', $dockerfile);
        $this->assertStringContainsString('pecl install redis', $dockerfile);
        $this->assertStringContainsString('docker-php-ext-enable redis', $dockerfile);

        $compose = file_get_contents(dirname(base_path()) . DIRECTORY_SEPARATOR . 'docker-compose.yml');
        $this->assertIsString($compose);
        $this->assertStringNotContainsString('--default-authentication-plugin', $compose);

        // Verify separated queue-worker (default) and ai-queue-worker (redis_ai)
        $this->assertStringContainsString('queue:work", "redis", "--queue=default", "--tries=3", "--timeout=60"', $compose);
        $this->assertStringContainsString('ai-queue-worker:', $compose);
        $this->assertStringContainsString('queue:work", "redis_ai", "--queue=ai-high,ai-default,ai-low", "--tries=3", "--timeout=60"', $compose);
        $this->assertSame(3, substr_count($compose, 'REDIS_CLIENT: phpredis'));
    }

    public function test_all_ai_and_trustedproxy_env_keys_are_synchronized_and_safe_across_templates(): void
    {
        $rootDir = dirname(base_path());
        $templates = [
            '.env.example' => file_get_contents($rootDir . DIRECTORY_SEPARATOR . '.env.example'),
            '.env.staging.example' => file_get_contents($rootDir . DIRECTORY_SEPARATOR . '.env.staging.example'),
            'backend/.env.example' => file_get_contents(base_path('.env.example')),
            'docker-compose.yml' => file_get_contents($rootDir . DIRECTORY_SEPARATOR . 'docker-compose.yml'),
        ];

        $requiredKeys = [
            'AI_ENABLED',
            'AI_PROVIDER',
            'AI_SEARCH_ENABLED',
            'GEMINI_API_KEY',
            'GEMINI_BASE_URL',
            'GEMINI_TIER',
            'GEMINI_MODEL',
            'GEMINI_COMPLEX_MODEL',
            'GEMINI_EXPERIMENTAL_MODEL',
            'GEMINI_EXPERIMENTAL_ENABLED',
            'GEMINI_EMBEDDING_MODEL',
            'GEMINI_EMBEDDING_DIMENSIONS',
            'AI_REQUEST_TIMEOUT',
            'AI_ASYNC_TIMEOUT',
            'AI_VERIFY_SSL',
            'AI_QUOTA_TIMEZONE',
            'AI_SEARCH_FREE_DAILY_LIMIT',
            'AI_SEARCH_USER_RPM',
            'AI_SEARCH_IP_THROTTLE',
            'AI_QUEUE_HIGH',
            'AI_QUEUE_DEFAULT',
            'AI_QUEUE_LOW',
            'AI_ORCHESTRATOR_LOCK_WAIT',
            'AI_QUEUE_RETRY_AFTER',
            'AI_QUEUE_WORKER_TIMEOUT',
            'AI_MAX_CONCURRENT_JOBS',
            'AI_HYBRID_ALPHA',
            'AI_SEMANTIC_THRESHOLD',
            'AI_HYBRID_CANDIDATE_LIMIT',
            'AI_QUERY_EMBEDDING_CACHE_TTL',
            'TRUSTED_PROXIES',
            'REDIS_CLIENT',
            'REDIS_QUEUE_RETRY_AFTER',
        ];

        foreach ($templates as $name => $content) {
            $this->assertIsString($content, "Missing template {$name}");
            $this->assertDoesNotMatchRegularExpression('/AIza[0-9A-Za-z\-_]{10,}/', $content, "{$name} must never contain a real API key");

            foreach ($requiredKeys as $key) {
                $this->assertStringContainsString($key, $content, "{$name} is missing {$key}");
            }
        }

        // All AI feature flags must default to false in staging and compose
        $staging = $templates['.env.staging.example'];
        $this->assertStringContainsString('AI_ENABLED=false', $staging);
        $this->assertStringContainsString('AI_SEARCH_ENABLED=false', $staging);
        $this->assertStringContainsString("TRUSTED_PROXIES=\n", str_replace("\r\n", "\n", $staging));
        $this->assertSame([], config('trustedproxy.proxies'));
        $this->assertFalse((bool) Config::get('ai.enabled', false));
    }
}
