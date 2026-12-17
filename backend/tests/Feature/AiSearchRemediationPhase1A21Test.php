<?php

namespace Tests\Feature;

use App\Models\Comic;
use App\Models\Genre;
use App\Models\Tag;
use App\Models\User;
use App\Services\AiSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AiSearchRemediationPhase1A21Test extends TestCase
{
    use RefreshDatabase;

    private User $creator;
    private User $reader;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests describe one model; switching models is covered by AiModelChainTest.
        Config::set('ai.text_models.models', ['gemini-3.5-flash-lite']);

        Http::preventStrayRequests();

        $this->creator = User::create([
            'name' => 'Creator 1A21',
            'email' => 'creator1a21@example.com',
            'password' => 'secret123',
            'role' => 'creator',
        ]);

        $this->reader = User::create([
            'name' => 'Reader 1A21',
            'email' => 'reader1a21@example.com',
            'password' => 'secret123',
            'role' => 'reader',
        ]);

        $this->admin = User::create([
            'name' => 'Admin 1A21',
            'email' => 'admin1a21@example.com',
            'password' => 'secret123',
            'role' => 'admin',
        ]);

        Config::set('ai.enabled', true);
        Config::set('ai.features.search', true);
        Config::set('ai.gemini.api_key', 'mock-only-1a21-key');
        Config::set('ai.gemini.model', 'gemini-3.5-flash-lite');
        Config::set('ai.gemini.models.default_text', 'gemini-3.5-flash-lite');
        Config::set('ai.gemini.models.embedding', 'gemini-embedding-001');
        Config::set('ai.gemini.embedding_model', 'gemini-embedding-001');
        Config::set('ai.gemini.embedding_dimensions', 768);
        Config::set('ai.quota.features.search.free_daily_limit', 50);
        Config::set('ai.quota.features.search.rpm_limit', 50);
        Config::set('ai.quota.features.search.ip_throttle_per_minute', 50);
    }

    private function unitVector(int $dim = 0): array
    {
        $vec = array_fill(0, 768, 0.0);
        $vec[$dim % 768] = 1.0;

        return $vec;
    }

    private function createComicWithEmbedding(array $attrs, array $genreIds = [], array $tagIds = [], int $vecDim = 1): Comic
    {
        $comic = Comic::forceCreate(array_merge([
            'title' => 'Kiếm Vũ Giang Hồ',
            'slug' => 'kiem-vu-' . uniqid(),
            'author_name' => 'Tác Giả',
            'user_id' => $this->creator->id,
            'description' => 'Hành trình kiếm đạo và pháp thuật.',
            'cover_path' => 'placeholders/comics/demo.webp',
            'age_rating' => '13+',
            'status' => 'ongoing',
            'approval_status' => 'approved',
            'approved_by' => $this->admin->id,
            'approved_at' => now(),
            'views_count' => 100,
        ], $attrs));

        if (! empty($genreIds)) {
            $comic->genres()->attach($genreIds);
        }
        if (! empty($tagIds)) {
            $comic->tags()->attach($tagIds);
        }

        $comic->load(['genres', 'tags']);
        $corpus = AiSearchService::buildComicCorpus($comic);
        $comic->embedding = $this->unitVector($vecDim);
        $comic->embedding_hash = hash('sha256', $corpus);
        $comic->save();

        return $comic;
    }

    public function test_hybrid_search_supports_multiple_status_filters_and_preserves_scalar(): void
    {
        $ongoing = $this->createComicWithEmbedding(['title' => 'Chiến Binh Đang Ra', 'status' => 'ongoing', 'views_count' => 300], vecDim: 2);
        $completed = $this->createComicWithEmbedding(['title' => 'Chiến Binh Hoàn Thành', 'status' => 'completed', 'views_count' => 200], vecDim: 2);
        $hiatus = $this->createComicWithEmbedding(['title' => 'Chiến Binh Tạm Ngưng', 'status' => 'hiatus', 'views_count' => 100], vecDim: 2);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'embedding' => ['values' => $this->unitVector(2)],
                'usageMetadata' => ['promptTokenCount' => 5, 'totalTokenCount' => 5],
            ], 200),
        ]);

        /** @var AiSearchService $search */
        $search = app(AiSearchService::class);

        // 1. Scalar status preserved
        $scalar = $search->searchHybrid('Chiến Binh', ['status' => 'ongoing'], 10);
        $this->assertSame([$ongoing->id], array_column($scalar, 'id'));

        // 2. Multi-select status array returns ongoing + completed and excludes hiatus
        $multi = $search->searchHybrid('Chiến Binh', ['status' => ['ongoing', 'completed']], 10);
        $multiIds = array_column($multi, 'id');
        $this->assertContains($ongoing->id, $multiIds);
        $this->assertContains($completed->id, $multiIds);
        $this->assertNotContains($hiatus->id, $multiIds);
        $this->assertSame($multiIds, array_values(array_unique($multiIds)));

        // 3. Empty status array treats as default approved non-draft (returns all 3)
        $emptyStatus = $search->searchHybrid('Chiến Binh', ['status' => []], 10);
        $this->assertCount(3, $emptyStatus);

        // 4. Duplicate status values in array produce zero duplicate comic rows
        $dupStatus = $search->searchHybrid('Chiến Binh', ['status' => ['ongoing', 'ongoing', 'completed']], 10);
        $this->assertCount(2, $dupStatus);
    }

    public function test_hybrid_search_supports_multiple_genre_and_tag_filters_combined_with_pagination(): void
    {
        $gAction = Genre::create(['name' => 'Hành Động', 'slug' => 'hanh-dong']);
        $gComedy = Genre::create(['name' => 'Hài Hước', 'slug' => 'hai-huoc']);
        $gHorror = Genre::create(['name' => 'Kinh Dị', 'slug' => 'kinh-di']);

        $tMagic = Tag::create(['name' => 'Ma Pháp', 'slug' => 'ma-phap']);
        $tSword = Tag::create(['name' => 'Kiếm Thuật', 'slug' => 'kiem-thuat']);
        $tSchool = Tag::create(['name' => 'Học Đường', 'slug' => 'hoc-duong']);

        $c1 = $this->createComicWithEmbedding(['title' => 'Kiếm Khách Hành Động', 'status' => 'ongoing', 'views_count' => 500], [$gAction->id, $gComedy->id], [$tSword->id, $tMagic->id], vecDim: 3);
        $c2 = $this->createComicWithEmbedding(['title' => 'Pháp Sư Hài Hước', 'status' => 'completed', 'views_count' => 400], [$gComedy->id], [$tMagic->id], vecDim: 3);
        $c3 = $this->createComicWithEmbedding(['title' => 'Ác Mộng Học Đường', 'status' => 'hiatus', 'views_count' => 300], [$gHorror->id], [$tSchool->id], vecDim: 3);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'series' => null,
                        'characters' => [],
                        'remembered_events' => [],
                        'opponent_description' => null,
                        'visual_clues' => [],
                        'time_reference' => null,
                        'keywords' => ['kiếm', 'ma pháp'],
                        'search_intent' => 'comic_or_chapter',
                        'uncertainty_notes' => [],
                    ])]]],
                    'finishReason' => 'STOP',
                ]],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10, 'totalTokenCount' => 20],
            ], 200),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-001:embedContent' => Http::response([
                'embedding' => ['values' => $this->unitVector(3)],
                'usageMetadata' => ['promptTokenCount' => 5, 'totalTokenCount' => 5],
            ], 200),
        ]);

        /** @var AiSearchService $search */
        $search = app(AiSearchService::class);

        // Multiple genres (slugs + numeric IDs), non-existent IDs safe, no duplicates despite c1 matching BOTH genres
        $byGenres = $search->searchHybrid('ma pháp', ['genre' => ['hanh-dong', 'hai-huoc', '999999']], 10);
        $this->assertCount(2, $byGenres);
        $this->assertEqualsCanonicalizing([$c1->id, $c2->id], array_column($byGenres, 'id'));
        $expectedOrder = array_column($byGenres, 'id');

        $byGenreIds = $search->searchHybrid('ma pháp', ['genre' => [(string) $gAction->id, (string) $gComedy->id]], 10);
        $this->assertSame($expectedOrder, array_column($byGenreIds, 'id'));

        // Multiple tags (no duplicate rows when comic has both tags)
        $byTags = $search->searchHybrid('ma pháp', ['tag' => ['ma-phap', 'kiem-thuat']], 10);
        $this->assertSame($expectedOrder, array_column($byTags, 'id'));

        // Combined: status + genre + tag + Unicode via HTTP API endpoint (comma-separated & array)
        $apiComma = $this->actingAs($this->reader, 'sanctum')
            ->getJson('/api/ai-search?q=' . urlencode('ma pháp') . '&mode=ai&status=ongoing,completed&genre=hanh-dong,hai-huoc&tag=ma-phap,kiem-thuat')
            ->assertOk()
            ->assertJsonPath('meta.ai_used', true);
        $apiOrder = array_column($apiComma->json('data'), 'id');
        $this->assertCount(2, $apiOrder);
        $this->assertEqualsCanonicalizing([$c1->id, $c2->id], $apiOrder);

        // API array query params with pagination (page 2, limit 1 returns 2nd ranked item cleanly without altering ranking order)
        $apiArrayPage2 = $this->actingAs($this->reader, 'sanctum')
            ->getJson('/api/ai-search?q=' . urlencode('ma pháp') . '&mode=ai&status[]=ongoing&status[]=completed&genre[]=' . $gAction->id . '&genre[]=' . $gComedy->id . '&limit=1&page=2')
            ->assertOk();
        $this->assertSame([$apiOrder[1]], array_column($apiArrayPage2->json('data'), 'id'));

        // Non-existent tag/genre yields empty results cleanly
        $emptyRes = $search->searchHybrid('ma pháp', ['tag' => ['khong-ton-tai']], 10);
        $this->assertSame([], $emptyRes);
    }

    public function test_multi_select_validation_rejects_nested_arrays_oversized_arrays_and_invalid_values(): void
    {
        // Nested array -> 422 (never 500 TypeError)
        $this->getJson('/api/ai-search?q=kiem&genre[0][0]=hanh-dong')->assertStatus(422);
        $this->getJson('/api/ai-search?q=kiem&status[0][bad]=ongoing')->assertStatus(422);

        // Invalid status inside array -> 422
        $this->getJson('/api/ai-search?q=kiem&status[]=ongoing&status[]=unknown_status')->assertStatus(422);

        // Excessive array size (>20 genres) -> 422
        $tooMany = implode('&', array_map(fn ($i) => "genre[]=g{$i}", range(1, 21)));
        $this->getJson('/api/ai-search?q=kiem&' . $tooMany)->assertStatus(422);

        // SQL injection string in filter treated strictly as literal parameter binding (returns 0 results, never error)
        $this->getJson('/api/ai-search?q=kiem&genre=' . urlencode("' OR 1=1 --"))
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_request_id_is_present_and_preserved_across_all_http_statuses_and_exceptions(): void
    {
        // Define isolated test-only API route throwing unhandled RuntimeException to verify HTTP 500 logging + X-Request-Id
        Route::middleware('api')->get('/api/_test-phase1a21-error-500', function () {
            throw new \RuntimeException('Simulated Phase 1A21 internal failure');
        });

        // 1. HTTP 200 with valid X-Request-Id preserved
        $r200 = $this->getJson('/api/ai-search?q=kiem&mode=normal', ['X-Request-Id' => 'req-valid-200-001'])
            ->assertOk()
            ->assertHeader('X-Request-Id', 'req-valid-200-001');
        $this->assertSame('req-valid-200-001', $r200->json('meta.request_id'));

        // 2. Missing, empty, oversized, invalid chars, CRLF injection, invalid UTF-8 -> replaced with safe UUID
        foreach ([
            ['label' => 'missing', 'headers' => []],
            ['label' => 'empty', 'headers' => ['X-Request-Id' => '   ']],
            ['label' => 'oversized', 'headers' => ['X-Request-Id' => str_repeat('a', 65)]],
            ['label' => 'invalid-chars', 'headers' => ['X-Request-Id' => '<script>alert(1)</script>']],
            ['label' => 'crlf', 'headers' => ['X-Request-Id' => "req-crlf-1234\r\nX-Evil: 1"]],
            ['label' => 'api-key-leak', 'headers' => ['X-Request-Id' => 'AIzaSyFakeKeyAttempt12345']],
        ] as $case) {
            $res = $this->getJson('/api/ai-search?q=kiem&mode=normal', $case['headers'])->assertOk();
            $returnedId = (string) $res->headers->get('X-Request-Id');
            $this->assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', $returnedId, "Case {$case['label']} must generate UUID");
            $this->assertStringNotContainsString("\r", $returnedId);
            $this->assertStringNotContainsString("\n", $returnedId);
            $this->assertStringNotContainsString('AIza', $returnedId);
        }

        // 3. HTTP 401 Unauthenticated preserves valid X-Request-Id
        $this->getJson('/api/creator/withdrawals', ['X-Request-Id' => 'req-unauth-401-01'])
            ->assertStatus(401)
            ->assertHeader('X-Request-Id', 'req-unauth-401-01');

        // 4. HTTP 403 Forbidden (Admin blocked from Creator Withdrawal API) preserves valid X-Request-Id
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/creator/withdrawals', ['X-Request-Id' => 'req-forbid-403-01'])
            ->assertStatus(403)
            ->assertHeader('X-Request-Id', 'req-forbid-403-01');

        // 5. HTTP 404 Not Found preserves valid X-Request-Id
        $this->getJson('/api/comics/non-existent-comic-slug-1a21', ['X-Request-Id' => 'req-notfound-404'])
            ->assertStatus(404)
            ->assertHeader('X-Request-Id', 'req-notfound-404');

        // 6. HTTP 422 ValidationException preserves valid X-Request-Id (and replaces unsafe ID)
        $this->getJson('/api/ai-search?q=', ['X-Request-Id' => 'req-invalid-422-1'])
            ->assertStatus(422)
            ->assertHeader('X-Request-Id', 'req-invalid-422-1');

        $r422Unsafe = $this->getJson('/api/ai-search?q=', ['X-Request-Id' => "bad\r\nid"])
            ->assertStatus(422);
        $this->assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', (string) $r422Unsafe->headers->get('X-Request-Id'));

        // 7. HTTP 429 ThrottleRequestsException preserves valid X-Request-Id & Retry-After without Gemini call
        Config::set('ai.quota.features.search.ip_throttle_per_minute', 2);
        $this->actingAs($this->reader, 'sanctum')->getJson('/api/ai-search?q=kiem&mode=normal')->assertOk();
        $this->actingAs($this->reader, 'sanctum')->getJson('/api/ai-search?q=kiem&mode=normal')->assertOk();
        $r429 = $this->actingAs($this->reader, 'sanctum')
            ->getJson('/api/ai-search?q=kiem&mode=normal', ['X-Request-Id' => 'req-throttle-429-1']);
        $r429->assertStatus(429)
            ->assertHeader('X-Request-Id', 'req-throttle-429-1');
        $this->assertNotNull($r429->headers->get('Retry-After'));

        // Throttled 429 with unsafe client header gets fresh safe UUID (never reflects unsafe header)
        $r429Unsafe = $this->actingAs($this->reader, 'sanctum')
            ->getJson('/api/ai-search?q=kiem&mode=normal', ['X-Request-Id' => 'bad!@#']);
        $r429Unsafe->assertStatus(429);
        $this->assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', (string) $r429Unsafe->headers->get('X-Request-Id'));
        Http::assertSentCount(0);

        // 8. HTTP 500 Exception Handler logs exact request_id and returns same X-Request-Id + X-Error-Reference
        Log::spy();

        $r500 = $this->getJson('/api/_test-phase1a21-error-500', ['X-Request-Id' => 'req-server-500-01']);
        $r500->assertStatus(500)
            ->assertHeader('X-Request-Id', 'req-server-500-01');
        $this->assertNotEmpty($r500->headers->get('X-Error-Reference'));

        Log::shouldHaveReceived('error')
            ->withArgs(function (string $msg, array $context) {
                return str_contains($msg, 'Simulated Phase 1A21 internal failure')
                    && ($context['request_id'] ?? null) === 'req-server-500-01';
            })
            ->atLeast()
            ->once();
    }
}
