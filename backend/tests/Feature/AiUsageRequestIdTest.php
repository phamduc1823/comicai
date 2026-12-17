<?php

namespace Tests\Feature;

use App\Jobs\GenerateComicEmbeddingJob;
use App\Models\AiUsageLog;
use App\Models\Comic;
use App\Models\Genre;
use App\Models\User;
use App\Services\AI\AiUsageTracker;
use App\Services\AI\DTO\AiRequestOptions;
use App\Services\AI\GeminiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class AiUsageRequestIdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests describe one model; switching models is covered by AiModelChainTest.
        Config::set('ai.text_models.models', ['gemini-3.5-flash-lite']);
        Http::preventStrayRequests();
    }

    public function test_fresh_migrations_create_nullable_indexed_non_unique_request_id(): void
    {
        $this->assertTrue(Schema::hasTable('ai_usage_logs'));
        $this->assertTrue(Schema::hasColumn('ai_usage_logs', 'request_id'));

        $indexes = DB::select("PRAGMA index_list('ai_usage_logs')");
        $indexMap = [];
        foreach ($indexes as $idx) {
            $indexMap[$idx->name] = (bool) $idx->unique;
        }

        $this->assertArrayHasKey('idx_ai_usage_request_id', $indexMap);
        $this->assertFalse($indexMap['idx_ai_usage_request_id'], 'request_id index must NOT be unique so multiple usage rows can share one operation.');

        $sharedRequestId = (string) Str::uuid();
        $row1 = AiUsageLog::create([
            'request_id' => $sharedRequestId,
            'actor_type' => 'guest',
            'task_type' => 'query_understanding',
            'provider' => 'gemini',
            'model' => 'gemini-3.5-flash-lite',
            'status' => 'success',
        ]);
        $row2 = AiUsageLog::create([
            'request_id' => $sharedRequestId,
            'actor_type' => 'guest',
            'task_type' => 'embedding',
            'provider' => 'gemini',
            'model' => 'gemini-embedding-001',
            'status' => 'success',
        ]);

        $this->assertSame(2, AiUsageLog::where('request_id', $sharedRequestId)->count());
        $this->assertNotSame($row1->id, $row2->id);
    }

    public function test_additive_migration_preserves_legacy_rows_and_rollback_preserves_table_and_data(): void
    {
        $originalDefault = Config::get('database.default');
        Config::set('database.connections.sqlite_legacy', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite_legacy');
        Config::set('database.default', 'sqlite_legacy');

        try {
            Schema::create('users', function ($table) {
                $table->id();
            });
            Schema::create('coin_transactions', function ($table) {
                $table->id();
            });

            $createMigration = require base_path('database/migrations/2026_12_14_000001_create_ai_usage_logs_table.php');
            $createMigration->up();

            $this->assertFalse(Schema::hasColumn('ai_usage_logs', 'request_id'));

            // Legacy row inserted prior to 000002 migration
            DB::table('ai_usage_logs')->insert([
                'actor_type' => 'guest',
                'task_type' => 'legacy_search',
                'provider' => 'gemini',
                'model' => 'gemini-3.5-flash-lite',
                'reference_type' => 'comic',
                'reference_id' => 42,
                'status' => 'success',
                'created_at' => now(),
            ]);

            $addMigration = require base_path('database/migrations/2026_12_14_000002_add_request_id_to_ai_usage_logs_table.php');
            $addMigration->up();

            $this->assertTrue(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $legacyRow = DB::table('ai_usage_logs')->where('task_type', 'legacy_search')->first();
            $this->assertNotNull($legacyRow);
            $this->assertNull($legacyRow->request_id);
            $this->assertSame(42, (int) $legacyRow->reference_id);

            // Rollback of additive migration removes only request_id column/index and preserves legacy row
            $addMigration->down();

            $this->assertTrue(Schema::hasTable('ai_usage_logs'));
            $this->assertFalse(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertSame(1, DB::table('ai_usage_logs')->where('task_type', 'legacy_search')->count());
        } finally {
            Config::set('database.default', $originalDefault);
            DB::purge('sqlite_legacy');
        }
    }

    public function test_usage_tracker_auto_generates_uuid_rejects_invalid_and_preserves_reference_id(): void
    {
        $tracker = app(AiUsageTracker::class);

        // Missing request_id auto-generates UUID and keeps reference_id distinct
        $log = $tracker->record([
            'task_type' => 'summary',
            'model' => 'gemini-3.5-flash-lite',
            'reference_type' => 'comic',
            'reference_id' => 77,
            'status' => 'success',
        ]);

        $this->assertNotNull($log);
        $this->assertTrue(Str::isUuid((string) $log->request_id));
        $this->assertSame('comic', $log->reference_type);
        $this->assertSame(77, $log->reference_id);

        // Invalid or secret-like request_id is rejected and never persisted
        foreach (['bad id with spaces', 'AIzaFakeSecretKey123456', 'short', '<script>alert(1)</script>'] as $invalidId) {
            $rejected = $tracker->record([
                'request_id' => $invalidId,
                'task_type' => 'summary',
                'model' => 'gemini-3.5-flash-lite',
                'status' => 'success',
            ]);
            $this->assertNull($rejected);
            $this->assertDatabaseMissing('ai_usage_logs', ['request_id' => $invalidId]);
        }

        $this->expectException(InvalidArgumentException::class);
        AiUsageLog::create([
            'request_id' => 'AIzaSecretCannotBeStoredInRequestId',
            'actor_type' => 'guest',
            'task_type' => 'summary',
            'provider' => 'gemini',
            'model' => 'gemini-3.5-flash-lite',
            'status' => 'success',
        ]);
    }

    public function test_request_id_propagates_across_http_search_hybrid_embedding_and_retries(): void
    {
        Config::set('ai.enabled', true);
        Config::set('ai.features.search', true);
        Config::set('ai.gemini.api_key', 'AIzaFakeCorrelationTestKey123456789');
        Config::set('ai.gemini.models.default_text', 'gemini-3.5-flash-lite');
        Config::set('ai.gemini.embedding_model', 'gemini-embedding-001');
        Config::set('ai.gemini.embedding_dimensions', 4);

        $author = User::create([
            'name' => 'Author Corr',
            'email' => 'author_corr@test.com',
            'password' => bcrypt('password123'),
        ]);
        $genre = Genre::create(['name' => 'Hành động', 'slug' => 'hanh-dong']);
        $comic = Comic::create([
            'user_id' => $author->id,
            'title' => 'Đảo Hải Tặc Correlation',
            'slug' => 'dao-hai-tac-correlation',
            'author_name' => 'Oda',
            'description' => 'Truyện hải tặc phiêu lưu',
            'cover_path' => 'covers/corr.jpg',
            'status' => 'ongoing',
            'embedding' => [0.5, 0.5, 0.5, 0.5],
            'embedding_hash' => hash('sha256', 'seed'),
        ]);
        $comic->approval_status = 'approved';
        $comic->save();
        $comic->genres()->attach($genre->id);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'series' => 'Đảo Hải Tặc',
                        'characters' => [],
                        'remembered_events' => [],
                        'opponent_description' => null,
                        'visual_clues' => [],
                        'time_reference' => null,
                        'keywords' => ['hải tặc'],
                        'search_intent' => 'find_comic',
                        'uncertainty_notes' => [],
                    ])]]],
                    'finishReason' => 'STOP',
                ]],
                'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 15, 'totalTokenCount' => 35],
            ], 200),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-001:embedContent*' => Http::response([
                'embedding' => ['values' => [1.0, 1.0, 1.0, 1.0]],
                'usageMetadata' => ['promptTokenCount' => 8, 'totalTokenCount' => 8],
            ], 200),
        ]);

        $incomingCorrelationId = 'req-search-' . Str::uuid();
        $res = $this->withHeaders(['X-Request-Id' => $incomingCorrelationId])
            ->getJson('/api/ai-search?q=truyen+hai+tac&mode=ai');

        $res->assertStatus(200);

        $logs = AiUsageLog::where('request_id', $incomingCorrelationId)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(['query_understanding', 'embedding'], $logs->pluck('task_type')->all());
    }

    public function test_gemini_client_retries_share_same_request_id_across_failed_and_success_attempts(): void
    {
        Config::set('ai.enabled', true);
        Config::set('ai.gemini.api_key', 'AIzaFakeRetryCorrTestKey123456789');

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::sequence()
                ->push(['error' => ['message' => 'Busy']], 503)
                ->push([
                    'candidates' => [['content' => ['parts' => [['text' => 'OK']]], 'finishReason' => 'STOP']],
                    'usageMetadata' => ['promptTokenCount' => 5, 'candidatesTokenCount' => 1, 'totalTokenCount' => 6],
                ], 200),
        ]);

        $retryReqId = (string) Str::uuid();
        $aiResponse = app(GeminiClient::class)->generateContent(new AiRequestOptions(
            taskType: 'retry_correlation_test',
            model: 'gemini-3.5-flash-lite',
            parts: [['text' => 'test']],
            maxRetries: 1,
            requestId: $retryReqId,
        ));

        $this->assertSame($retryReqId, $aiResponse->requestId);
        $retryLogs = AiUsageLog::where('request_id', $retryReqId)->orderBy('id')->get();
        $this->assertCount(2, $retryLogs);
        $this->assertSame(['failed', 'success'], $retryLogs->pluck('status')->all());
    }

    public function test_queue_job_preserves_correlation_request_id_and_append_only_holds(): void
    {
        Config::set('ai.enabled', true);
        Config::set('ai.features.search', true);
        Config::set('ai.gemini.api_key', 'AIzaFakeQueueJobCorrKey123456789');
        Config::set('ai.gemini.embedding_model', 'gemini-embedding-001');
        Config::set('ai.gemini.embedding_dimensions', 4);

        $author = User::create([
            'name' => 'Author Job',
            'email' => 'author_job@test.com',
            'password' => bcrypt('password123'),
        ]);
        $comic = Comic::create([
            'user_id' => $author->id,
            'title' => 'Comic Job Correlation',
            'slug' => 'comic-job-correlation',
            'author_name' => 'Author',
            'description' => 'Mô tả truyện job correlation',
            'cover_path' => 'covers/job.jpg',
            'status' => 'ongoing',
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-001:embedContent*' => Http::response([
                'embedding' => ['values' => [1.0, 0.0, 1.0, 0.0]],
                'usageMetadata' => ['promptTokenCount' => 12, 'totalTokenCount' => 12],
            ], 200),
        ]);

        $jobCorrelationId = 'job-emb-' . Str::uuid();
        $job = new GenerateComicEmbeddingJob($comic->id, $jobCorrelationId);
        app()->call([$job, 'handle']);

        $jobLog = AiUsageLog::where('request_id', $jobCorrelationId)->first();
        $this->assertNotNull($jobLog);
        $this->assertSame('embedding', $jobLog->task_type);
        $this->assertSame('system_job', $jobLog->actor_type);

        // Append-only Eloquent guard remains enforced
        $this->expectException(LogicException::class);
        $jobLog->delete();
    }

    public function test_migration_000002_handles_missing_index_missing_column_missing_table_and_idempotency(): void
    {
        $originalDefault = Config::get('database.default');
        Config::set('database.connections.sqlite_0002_edge', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite_0002_edge');
        Config::set('database.default', 'sqlite_0002_edge');

        try {
            $addMigration = require base_path('database/migrations/2026_12_14_000002_add_request_id_to_ai_usage_logs_table.php');

            // Case 4: Table does not exist -> both up() and down() are safe no-ops
            $this->assertFalse(Schema::hasTable('ai_usage_logs'));
            $addMigration->up();
            $addMigration->down();
            $this->assertFalse(Schema::hasTable('ai_usage_logs'));

            Schema::create('users', function ($table) {
                $table->id();
            });
            Schema::create('coin_transactions', function ($table) {
                $table->id();
            });

            $createMigration = require base_path('database/migrations/2026_12_14_000001_create_ai_usage_logs_table.php');
            $createMigration->up();

            DB::table('ai_usage_logs')->insert([
                'actor_type' => 'guest',
                'task_type' => 'edge_case_seed',
                'provider' => 'gemini',
                'model' => 'gemini-3.5-flash-lite',
                'status' => 'success',
                'created_at' => now(),
            ]);

            // Case 3: Column does not exist -> down() is safe no-op, up() creates column + index
            $addMigration->down();
            $this->assertFalse(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertFalse(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));

            $addMigration->up();
            $this->assertTrue(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertTrue(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));

            // Case 5 (part 1): up() and down() idempotency when both exist
            $addMigration->up();
            $this->assertTrue(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertTrue(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));

            // Case 2: Column exists but index is manually missing -> up() restores index, down() drops column without failing
            Schema::table('ai_usage_logs', function ($table) {
                $table->dropIndex('idx_ai_usage_request_id');
            });
            $this->assertTrue(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertFalse(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));

            $addMigration->up();
            $this->assertTrue(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertTrue(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));

            Schema::table('ai_usage_logs', function ($table) {
                $table->dropIndex('idx_ai_usage_request_id');
            });
            $this->assertTrue(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertFalse(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));

            $addMigration->down();
            $this->assertFalse(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertFalse(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));

            // Case 5 (part 2): Repeated down() when neither column nor index exists is safe no-op
            $addMigration->down();
            $this->assertFalse(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertFalse(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));

            // Case 1: Both column and index exist -> down() drops both cleanly while preserving rows
            $addMigration->up();
            $this->assertTrue(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertTrue(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));

            $addMigration->down();
            $this->assertFalse(Schema::hasColumn('ai_usage_logs', 'request_id'));
            $this->assertFalse(Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id'));
            $this->assertSame(1, DB::table('ai_usage_logs')->where('task_type', 'edge_case_seed')->count());
        } finally {
            Config::set('database.default', $originalDefault);
            DB::purge('sqlite_0002_edge');
        }
    }
}
