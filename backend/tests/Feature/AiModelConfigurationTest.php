<?php

namespace Tests\Feature;

use App\Exceptions\NonRetryableEmbeddingException;
use App\Services\AI\AiProviderManager;
use App\Services\AI\Exceptions\AiNonRetryableException;
use App\Services\AI\PromptManager;
use App\Services\GeminiEmbeddingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiModelConfigurationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_target_models_resolve_accurately_for_all_approved_purposes(): void
    {
        Config::set('ai.gemini.models.default_text', 'gemini-3.5-flash-lite');
        Config::set('ai.gemini.models.complex_synthesis', 'gemini-3.8-flash');
        Config::set('ai.gemini.models.embedding', 'gemini-embedding-001');
        Config::set('ai.gemini.models.experimental_enabled', false);

        $manager = app(AiProviderManager::class);
        $promptSpec = app(PromptManager::class)->build('query_understanding', ['query' => 'truyện kiếm hiệp']);

        $this->assertSame('default_text', $promptSpec['model_role']);
        $this->assertSame('gemini-3.5-flash-lite', $manager->resolveModel('default_text', 'generateContent'));
        $this->assertSame('gemini-3.8-flash', $manager->resolveModel('complex_synthesis', 'generateContent'));
        $this->assertSame('gemini-embedding-001', $manager->resolveModel('embedding', 'embedContent'));

        Config::set('ai.gemini.models.experimental_enabled', true);
        $this->assertSame('gemini-4-hydrogen', $manager->resolveModel('experimental', 'generateContent'));
    }

    public function test_blocked_and_unallowlisted_models_are_rejected(): void
    {
        $manager = app(AiProviderManager::class);

        foreach (['gemini-3.5-flash', 'gemini-4-neon', 'gemini-4-carbon'] as $blocked) {
            try {
                $manager->assertModelAllowed($blocked, 'generateContent');
                $this->fail("Expected blocked model {$blocked} to be rejected.");
            } catch (AiNonRetryableException $e) {
                $this->assertSame('AI_MODEL_BLOCKED', $e->errorCode);
            }
        }

        foreach (['gemini-2.5-pro', 'gemini-1.5-flash', 'arbitrary-model-id'] as $unapproved) {
            try {
                $manager->assertModelAllowed($unapproved, 'generateContent');
                $this->fail("Expected unallowlisted model {$unapproved} to be rejected.");
            } catch (AiNonRetryableException $e) {
                $this->assertSame('AI_MODEL_NOT_ALLOWED', $e->errorCode);
            }
        }
    }

    public function test_wrong_purpose_models_are_rejected_for_operation(): void
    {
        $manager = app(AiProviderManager::class);

        // Decisions API model cannot use generateContent
        try {
            $manager->assertModelAllowed('gemini-decision-1', 'generateContent');
            $this->fail('Expected gemini-decision-1 to fail for generateContent.');
        } catch (AiNonRetryableException $e) {
            $this->assertSame('AI_MODEL_OPERATION_MISMATCH', $e->errorCode);
        }

        // Embedding model cannot use generateContent
        try {
            $manager->assertModelAllowed('gemini-embedding-001', 'generateContent');
            $this->fail('Expected gemini-embedding-001 to fail for generateContent.');
        } catch (AiNonRetryableException $e) {
            $this->assertSame('AI_MODEL_OPERATION_MISMATCH', $e->errorCode);
        }

        // Text model cannot use embedContent
        try {
            $manager->assertModelAllowed('gemini-3.5-flash-lite', 'embedContent');
            $this->fail('Expected gemini-3.5-flash-lite to fail for embedContent.');
        } catch (AiNonRetryableException $e) {
            $this->assertSame('AI_MODEL_OPERATION_MISMATCH', $e->errorCode);
        }

        Config::set('ai.gemini.api_key', 'AIzaFakeEmbeddingPurposeTestKey123456');
        $badEmbeddingService = new GeminiEmbeddingService(model: 'gemini-3.5-flash-lite');

        $this->expectException(NonRetryableEmbeddingException::class);
        $badEmbeddingService->embed('test corpus');
    }

    public function test_feature_flags_and_fallback_prevent_http_requests_when_disabled_or_model_blocked(): void
    {
        Config::set('ai.gemini.api_key', 'AIzaFakeDisabledTestKey123456789');

        // 1. AI_ENABLED=false never sends HTTP requests and falls back cleanly
        Config::set('ai.enabled', false);
        Config::set('ai.features.search', true);

        $resDisabled = $this->getJson('/api/ai-search?q=truyen+hanh+dong&mode=ai');
        $resDisabled->assertStatus(200)
            ->assertJsonPath('meta.is_fallback', true)
            ->assertJsonPath('meta.ai_used', false);

        // 2. If default_text is misconfigured to blocked model even when enabled, controller falls back safely
        Config::set('ai.enabled', true);
        Config::set('ai.features.search', true);
        Config::set('ai.gemini.models.default_text', 'gemini-3.5-flash');

        $resBlocked = $this->getJson('/api/ai-search?q=truyen+hanh+dong&mode=ai');
        $resBlocked->assertStatus(200)
            ->assertJsonPath('meta.is_fallback', true)
            ->assertJsonPath('meta.ai_used', false);

        Http::assertNothingSent();
    }
}
