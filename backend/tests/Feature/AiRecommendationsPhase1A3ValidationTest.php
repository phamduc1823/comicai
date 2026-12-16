<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\Chapter;
use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\Genre;
use App\Models\Tag;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AI\AiCoinBillingService;
use App\Services\AI\AiProviderManager;
use App\Services\AI\AiQuotaManager;
use App\Services\AI\AiRequestCoordinator;
use App\Services\AI\DTO\AiRequestLifecycleState;
use App\Services\AI\Exceptions\AiBillingNotConfiguredException;
use App\Services\AI\Exceptions\AiNonRetryableException;
use App\Services\AI\PromptManager;
use App\Services\AiSearchService;
use App\Services\FallbackSearchService;
use App\Services\GeminiEmbeddingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiRecommendationsPhase1A3ValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;
    private User $admin;
    private User $readerA;
    private User $readerB;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->creator = User::create([
            'name' => 'Creator Phase 1A3',
            'email' => 'creator1a3@example.com',
            'password' => 'Password123!',
            'role' => 'creator',
        ]);

        $this->admin = User::create([
            'name' => 'Admin Phase 1A3',
            'email' => 'admin1a3@example.com',
            'password' => 'Password123!',
            'role' => 'admin',
        ]);

        $this->readerA = User::create([
            'name' => 'Reader A Phase 1A3',
            'email' => 'readera1a3@example.com',
            'password' => 'Password123!',
            'role' => 'reader',
        ]);

        $this->readerB = User::create([
            'name' => 'Reader B Phase 1A3',
            'email' => 'readerb1a3@example.com',
            'password' => 'Password123!',
            'role' => 'reader',
        ]);
    }

    private function createComic(array $attributes = []): Comic
    {
        $comic = Comic::create(array_merge([
            'title' => 'Truyện Đề Xuất Mẫu',
            'slug' => 'truyen-de-xuat-' . uniqid(),
            'author_name' => 'Tác Giả Mẫu',
            'user_id' => $this->creator->id,
            'description' => 'Mô tả truyện hành động phép thuật học đường.',
            'cover_path' => 'placeholders/comics/demo-cover.webp',
            'banner_path' => 'placeholders/comics/demo-banner.webp',
            'age_rating' => '13+',
            'status' => 'ongoing',
            'is_vip' => false,
            'price' => 0,
        ], $attributes));

        $comic->approval_status = $attributes['approval_status'] ?? 'approved';
        $comic->approved_by = $comic->approval_status === 'approved' ? ($attributes['approved_by'] ?? $this->admin->id) : null;
        $comic->approved_at = $comic->approval_status === 'approved' ? ($attributes['approved_at'] ?? now()) : null;
        $comic->views_count = $attributes['views_count'] ?? 0;
        $comic->follows_count = $attributes['follows_count'] ?? 0;
        $comic->is_featured = $attributes['is_featured'] ?? false;
        $comic->save();

        return $comic;
    }

    public function test_recommendation_specific_routes_and_ai_config_are_not_implemented_and_flags_remain_off(): void
    {
        // Confirm all AI features remain disabled in runtime config
        $this->assertFalse((bool) config('ai.enabled'));
        $this->assertFalse((bool) config('ai.features.search'));
        $this->assertFalse((bool) config('ai.features.chatbot'));
        $this->assertFalse((bool) config('ai.features.writer'));
        $this->assertFalse((bool) config('ai.features.ocr'));
        $this->assertFalse((bool) config('ai.features.moderation'));
        $this->assertFalse((bool) config('ai.features.summary'));
        $this->assertNull(config('ai.features.recommendations'));

        // Recommendations is NOT a registered feature in AiProviderManager or PromptManager
        $providerManager = app(AiProviderManager::class);
        $this->assertNotContains('recommendations', AiProviderManager::SUPPORTED_FEATURES);
        $this->assertFalse($providerManager->isFeatureEnabled('recommendations'));

        Config::set('ai.enabled', true);
        Config::set('ai.features.recommendations', true);
        $this->assertFalse($providerManager->isFeatureEnabled('recommendations'));

        $promptManager = app(PromptManager::class);
        $this->assertSame(['query_understanding' => 'v1', 'comic_chat' => 'v1', 'post_writer' => 'v1'], $promptManager->registeredTasks());

        try {
            $promptManager->build('recommendations', ['comic_id' => 1]);
            $this->fail('Expected AiNonRetryableException for unregistered recommendations prompt.');
        } catch (AiNonRetryableException $e) {
            $this->assertSame('AI_PROMPT_NOT_FOUND', $e->errorCode);
        }

        // Recommendation billing has no approved Coin price and throws AiBillingNotConfiguredException
        $billing = app(AiCoinBillingService::class);
        $this->assertNull($billing->getApprovedPrice('recommendations'));
        $this->assertFalse($billing->hasSufficientCoins($this->readerA, 'recommendations'));

        try {
            $billing->charge($this->readerA, 'recommendations', 'idem-rec-001');
            $this->fail('Expected AiBillingNotConfiguredException.');
        } catch (AiBillingNotConfiguredException $e) {
            $this->assertStringContainsString('recommendations', $e->getMessage());
        }

        // Dedicated Recommendation API endpoints do NOT exist yet (404)
        $this->getJson('/api/recommendations')->assertStatus(404);
        $this->getJson('/api/comics/truyen-bat-ky/related')->assertStatus(404);

        Sanctum::actingAs($this->readerA);
        $this->getJson('/api/user/recommendations')->assertStatus(404);

        $this->assertSame(0, Wallet::count());
        $this->assertSame(0, CoinTransaction::count());
        Http::assertNothingSent();
    }

    public function test_public_discovery_catalog_sorting_and_filtering_exclude_unapproved_and_invalid_vip(): void
    {
        $topViews = $this->createComic([
            'title' => 'Top Tuần Hợp Lệ',
            'slug' => 'top-tuan-hop-le',
            'views_count' => 9500,
            'follows_count' => 120,
            'is_featured' => false,
            'status' => 'ongoing',
        ]);

        $featured = $this->createComic([
            'title' => 'Truyện Nổi Bật Hợp Lệ',
            'slug' => 'truyen-noi-bat-hop-le',
            'views_count' => 4200,
            'follows_count' => 890,
            'is_featured' => true,
            'status' => 'completed',
        ]);

        $validVip = $this->createComic([
            'title' => 'Truyện VIP Có Giá',
            'slug' => 'truyen-vip-co-gia',
            'views_count' => 3100,
            'is_vip' => true,
            'price' => 30,
        ]);

        $invalidVipZeroPrice = $this->createComic([
            'title' => 'VIP Lỗi Giá 0',
            'slug' => 'vip-loi-gia-0',
            'views_count' => 99999,
            'is_vip' => true,
            'price' => 0,
        ]);

        $pendingComic = $this->createComic([
            'title' => 'Truyện Chờ Duyệt Bí Mật',
            'slug' => 'truyen-cho-duyet-bi-mat',
            'approval_status' => 'pending_review',
            'views_count' => 100000,
            'is_featured' => true,
            'is_vip' => true,
            'price' => 50,
            'status' => 'completed',
        ]);

        $draftComic = $this->createComic([
            'title' => 'Truyện Nháp Bí Mật',
            'slug' => 'truyen-nhap-bi-mat',
            'approval_status' => 'draft',
            'views_count' => 100000,
        ]);

        // 1. Weekly views sorting (excludes pending & draft)
        $resViews = $this->getJson('/api/comics?sort=weekly_views&per_page=10')->assertStatus(200);
        $idsViews = collect($resViews->json('data'))->pluck('id')->all();
        $this->assertSame($invalidVipZeroPrice->id, $idsViews[0]);
        $this->assertContains($topViews->id, $idsViews);
        $this->assertNotContains($pendingComic->id, $idsViews);
        $this->assertNotContains($draftComic->id, $idsViews);

        // 2. Follows sorting
        $resFollows = $this->getJson('/api/comics?sort=follows&per_page=10')->assertStatus(200);
        $idsFollows = collect($resFollows->json('data'))->pluck('id')->all();
        $this->assertSame($featured->id, $idsFollows[0]);

        // 3. Featured filter
        $resFeatured = $this->getJson('/api/comics?is_featured=1&per_page=10')->assertStatus(200);
        $idsFeatured = collect($resFeatured->json('data'))->pluck('id')->all();
        $this->assertSame([$featured->id], $idsFeatured);

        // 4. VIP filter enforces price > 0 and approved
        $resVip = $this->getJson('/api/comics?is_vip=1&per_page=10')->assertStatus(200);
        $idsVip = collect($resVip->json('data'))->pluck('id')->all();
        $this->assertSame([$validVip->id], $idsVip);

        // 5. Completed status filter
        $resCompleted = $this->getJson('/api/comics?status=completed&per_page=10')->assertStatus(200);
        $idsCompleted = collect($resCompleted->json('data'))->pluck('id')->all();
        $this->assertSame([$featured->id], $idsCompleted);

        Http::assertNothingSent();
    }

    public function test_user_signal_isolation_reading_history_follows_bookmarks_and_pii_sanitization(): void
    {
        $approvedComic = $this->createComic([
            'title' => 'Truyện Đang Đọc',
            'slug' => 'truyen-dang-doc',
        ]);
        $chapter1 = Chapter::create([
            'comic_id' => $approvedComic->id,
            'chapter_number' => 1,
            'title' => 'Chương 1',
            'slug' => 'chuong-1',
            'status' => 'published',
        ]);

        $pendingComic = $this->createComic([
            'title' => 'Truyện Chưa Duyệt',
            'slug' => 'truyen-chua-duyet',
            'approval_status' => 'pending_review',
        ]);
        $pendingChapter = Chapter::create([
            'comic_id' => $pendingComic->id,
            'chapter_number' => 1,
            'title' => 'Chương Nháp',
            'slug' => 'chuong-nhap',
            'status' => 'published',
        ]);

        // Reader A creates signals on approved comic, blocked on unapproved comic
        Sanctum::actingAs($this->readerA);
        $this->postJson("/api/comics/{$approvedComic->id}/reading-history", [
            'chapter_id' => $chapter1->id,
        ])->assertStatus(200);
        $this->postJson("/api/comics/{$approvedComic->id}/follow")->assertStatus(200);
        $this->postJson("/api/comics/{$approvedComic->id}/bookmark")->assertStatus(200);
        $this->postJson("/api/comics/{$approvedComic->slug}/rating", ['rating' => 5])->assertStatus(200);

        $this->postJson("/api/comics/{$pendingComic->id}/reading-history", [
            'chapter_id' => $pendingChapter->id,
        ])->assertStatus(404);
        $this->postJson("/api/comics/{$pendingComic->id}/follow")->assertStatus(404);
        $this->postJson("/api/comics/{$pendingComic->id}/bookmark")->assertStatus(404);
        $this->postJson("/api/comics/{$pendingComic->slug}/rating", ['rating' => 5])->assertStatus(404);

        // Reader B must see empty private signals (zero cross-user leakage)
        Sanctum::actingAs($this->readerB);
        $this->getJson('/api/user/reading-history')->assertStatus(200)->assertJsonCount(0, 'data');
        $this->getJson('/api/user/follows')->assertStatus(200)->assertJsonCount(0, 'data');
        $this->getJson('/api/user/bookmarks')->assertStatus(200)->assertJsonCount(0, 'data');
        $this->getJson("/api/comics/{$approvedComic->id}/reading-history")
            ->assertStatus(200)
            ->assertJsonPath('data', null);

        // Public catalog must never expose user PII
        $catalogRes = $this->getJson('/api/comics')->assertStatus(200);
        $rawBody = json_encode($catalogRes->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString($this->readerA->email, (string) $rawBody);
        $this->assertStringNotContainsString($this->creator->email, (string) $rawBody);

        Http::assertNothingSent();
    }

    public function test_recommendation_quota_billing_and_coordinator_isolation_never_hijack_search(): void
    {
        Config::set('ai.enabled', true);
        Config::set('ai.features.search', true);
        Config::set('ai.gemini.api_key', 'test-fake-gemini-key');

        $quotaManager = app(AiQuotaManager::class);
        $coordinator = app(AiRequestCoordinator::class);

        // 1. Coordinator denies recommendations cleanly (HTTP 503, AI_DISABLED)
        $execution = $coordinator->execute(
            feature: 'recommendations',
            modelRole: 'default_text',
            user: $this->readerA,
            ipAddress: '127.0.0.10',
            executor: function (): array {
                $this->fail('Executor must never run when recommendations feature is unsupported/disabled.');
            },
            requestId: 'rec-test-1a3-001'
        );

        $this->assertFalse($execution['ok']);
        $this->assertSame(AiRequestLifecycleState::FAILED, $execution['state']);
        $this->assertSame('AI_DISABLED', $execution['reason']);
        $this->assertSame(503, $execution['http_status']);
        $this->assertFalse($execution['should_fallback']);
        $this->assertNull($execution['mock_billing_id']);

        // 2. Direct AiQuotaManager fail-closed check when feature quota policy is unconfigured
        // Even if a custom subclass allowed recommendations through ProviderManager, quota manager must deny with AI_QUOTA_POLICY_UNCONFIGURED
        $this->assertNull($quotaManager->getFeatureFreeDailyLimit('recommendations'));
        $directReserve = $quotaManager->reserve('recommendations', 'gemini-3.5-flash-lite', $this->readerA, '127.0.0.10');
        $this->assertFalse($directReserve['allowed']);
        $this->assertSame('AI_DISABLED', $directReserve['reason']);

        // 3. Verify the Search free quota remains completely untouched (2)
        Config::set('ai.quota.features.search.free_daily_limit', 2);
        $this->assertSame(2, $quotaManager->getRemainingFreeDailyQuota('search', $this->readerA, '127.0.0.10'));
        $this->assertSame(0, AiUsageLog::count());
        $this->assertSame(0, Wallet::count());
        $this->assertSame(0, CoinTransaction::count());

        Http::assertNothingSent();
    }

    public function test_reusable_semantic_cosine_hybrid_and_privacy_gates_under_mock_gemini(): void
    {
        Config::set('ai.enabled', true);
        Config::set('ai.features.search', true);
        Config::set('ai.gemini.api_key', 'test-fake-gemini-key');
        Config::set('ai.hybrid.alpha', 0.7);
        Config::set('ai.hybrid.threshold', 0.35);

        // 1. Cosine similarity deterministic bounds
        $this->assertEqualsWithDelta(1.0, AiSearchService::cosineSimilarity([1.0, 0.0], [2.0, 0.0]), 0.0001);
        $this->assertEqualsWithDelta(0.0, AiSearchService::cosineSimilarity([1.0, 0.0], [0.0, 1.0]), 0.0001);
        $this->assertEqualsWithDelta(-1.0, AiSearchService::cosineSimilarity([1.0, 0.0], [-1.0, 0.0]), 0.0001);
        $this->assertSame(0.0, AiSearchService::cosineSimilarity([1.0, 0.0], [1.0]));
        $this->assertSame(0.0, AiSearchService::cosineSimilarity([0.0, 0.0], [1.0, 0.0]));
        $this->assertSame(0.0, AiSearchService::cosineSimilarity([NAN, 1.0], [1.0, 1.0]));

        // 2. Hybrid ranking + stale hash + non-approved exclusion + VIP privacy gate
        $actionGenre = Genre::create(['name' => 'Hành động', 'slug' => 'hanh-dong', 'is_active' => true]);
        $schoolTag = Tag::create(['name' => 'Học đường', 'slug' => 'hoc-duong']);

        $bestMatch = $this->createComic([
            'title' => 'Học Viện Kiếm Khí',
            'slug' => 'hoc-vien-kiem-khi',
            'views_count' => 500,
            'ai_summary' => 'Thiếu niên học kiếm thuật tại học viện phép thuật.',
        ]);
        $bestMatch->genres()->attach($actionGenre->id);
        $bestMatch->tags()->attach($schoolTag->id);
        $bestMatch->load(['genres', 'tags']);
        $bestMatch->embedding = [1.0, 0.0, 0.0, 0.0];
        $bestMatch->embedding_hash = hash('sha256', AiSearchService::buildComicCorpus($bestMatch));
        $bestMatch->save();

        $staleComic = $this->createComic([
            'title' => 'Tiệm Bánh Mùa Đông',
            'slug' => 'tiem-banh-mua-dong',
            'description' => 'Câu chuyện ẩm thực nhẹ nhàng không liên quan võ hiệp.',
            'views_count' => 9000,
        ]);
        $staleComic->embedding = [1.0, 0.0, 0.0, 0.0];
        $staleComic->embedding_hash = str_repeat('0', 64); // intentionally mismatched hash
        $staleComic->save();

        $pendingWithVector = $this->createComic([
            'title' => 'Truyện Chưa Duyệt Có Vector',
            'slug' => 'truyen-chua-duyet-co-vector',
            'approval_status' => 'pending_review',
            'views_count' => 99999,
        ]);
        $pendingWithVector->load(['genres', 'tags']);
        $pendingWithVector->embedding = [1.0, 0.0, 0.0, 0.0];
        $pendingWithVector->embedding_hash = hash('sha256', AiSearchService::buildComicCorpus($pendingWithVector));
        $pendingWithVector->save();

        // Mock Gemini embedContent:
        // Call 1 succeeds with unit vector [1, 0, 0, 0]; Calls 2..5 fail with 503 to verify fallback + quota release.
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'embedding' => [
                        'values' => [1.0, 0.0, 0.0, 0.0],
                    ],
                ], 200)
                ->push(['error' => ['message' => 'Service unavailable']], 503)
                ->push(['error' => ['message' => 'Service unavailable']], 503)
                ->push(['error' => ['message' => 'Service unavailable']], 503)
                ->push(['error' => ['message' => 'Service unavailable']], 503),
        ]);

        Config::set('ai.gemini.embedding_dimensions', 4);
        $embeddingService = new GeminiEmbeddingService(defaultDimensions: 4);
        $searchService = new AiSearchService(
            app(FallbackSearchService::class),
            $embeddingService
        );

        $results = $searchService->searchHybrid('học viện kiếm thuật tương tự', [], 10);
        $resultIds = array_column($results, 'id');

        $this->assertContains($bestMatch->id, $resultIds);
        $this->assertNotContains($staleComic->id, $resultIds);
        $this->assertNotContains($pendingWithVector->id, $resultIds);

        $today = app(AiQuotaManager::class)->quotaDateString();
        $this->assertSame(1, (int) Cache::get("ai:daily:global:gemini-embedding-001:{$today}", 0));

        Http::assertSent(function (Request $request) {
            return str_contains($request->url(), 'gemini-embedding-001:embedContent');
        });

        // 3. Upstream failure (503) triggers safe fallback + releases global embedding cap (daily count remains 1)
        $fallbackResults = $searchService->searchHybrid('kiếm khí', [], 5);
        $this->assertIsArray($fallbackResults);
        $this->assertNotEmpty($fallbackResults);
        $this->assertTrue((bool) ($fallbackResults[0]['is_fallback'] ?? false));
        $this->assertSame(1, (int) Cache::get("ai:daily:global:gemini-embedding-001:{$today}", 0));
    }
}
