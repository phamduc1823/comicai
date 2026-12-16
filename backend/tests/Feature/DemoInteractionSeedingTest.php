<?php

namespace Tests\Feature;

use App\Models\Comic;
use App\Models\ComicRating;
use App\Models\Comment;
use App\Models\Like;
use App\Models\Post;
use App\Models\User;
use App\Models\Wallet;
use App\Services\DemoData\DemoInteractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DemoInteractionSeedingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_demo_seeding_is_idempotent_preserves_real_data_and_cleans_up_cleanly(): void
    {
        $creator = User::create(['name' => 'Creator', 'email' => 'c@test.com', 'password' => 'pass']);
        $creator->role = 'creator';
        $creator->is_active = true;
        $creator->save();

        $readers = [];
        for ($i = 1; $i <= 6; $i++) {
            $r = User::create(['name' => "Reader {$i}", 'email' => "r{$i}@test.com", 'password' => 'pass']);
            $r->role = 'reader';
            $r->is_active = true;
            $r->save();
            $readers[] = $r;
        }

        Wallet::create(['user_id' => $creator->id, 'balance' => 500, 'debt_balance' => 0]);

        $comic = Comic::create([
            'title' => 'Test Comic',
            'slug' => 'test-comic',
            'author_name' => 'Creator',
            'user_id' => $creator->id,
            'cover_path' => 'comics/covers/test.webp',
            'views_count' => 0,
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        // Real existing rating that must NEVER be overwritten
        $realRating = ComicRating::create([
            'comic_id' => $comic->id,
            'user_id' => $readers[0]->id,
            'rating' => 2,
        ]);

        // Real existing post
        $realPost = Post::create([
            'user_id' => $readers[0]->id,
            'comic_id' => $comic->id,
            'content' => 'Real user post',
            'likes_count' => 0,
            'comments_count' => 0,
        ]);

        $service = app(DemoInteractionService::class);

        // 1. Dry-run writes nothing and creates no manifest
        $dry = $service->seed(true);
        $this->assertTrue($dry['dry_run']);
        $this->assertSame(1, Post::count());
        $this->assertSame(0, $comic->fresh()->views_count);
        $this->assertFalse(Storage::disk('local')->exists(DemoInteractionService::MANIFEST_PATH));
        $this->assertFalse(Storage::disk('local')->exists(DemoInteractionService::PENDING_MANIFEST_PATH));

        // 2. Real seed
        $res = $service->seed(false);
        $this->assertSame(27, Post::count());
        $seededViews = $comic->fresh()->views_count;
        $this->assertGreaterThanOrEqual(50, $seededViews);
        $this->assertTrue(Storage::disk('local')->exists(DemoInteractionService::MANIFEST_PATH));
        $this->assertFalse(Storage::disk('local')->exists(DemoInteractionService::PENDING_MANIFEST_PATH));

        // Real rating preserved
        $this->assertSame(2, $realRating->fresh()->rating);

        // Counters match exact COUNT(*)
        foreach (Post::all() as $p) {
            $this->assertSame(
                Like::where('likeable_type', 'post')->where('likeable_id', $p->id)->count(),
                (int) $p->likes_count
            );
            $this->assertSame(
                Comment::where('commentable_type', 'post')->where('commentable_id', $p->id)->count(),
                (int) $p->comments_count
            );
        }

        // Reply counters match exact COUNT(parent_id)
        foreach (Comment::whereNull('parent_id')->get() as $root) {
            $this->assertSame(
                Comment::where('parent_id', $root->id)->count(),
                (int) $root->replies_count
            );
        }

        // Financial tables untouched
        $this->assertSame(500, Wallet::where('user_id', $creator->id)->value('balance'));

        // 3. Idempotent re-run does not exceed 27 posts
        $service->seed(false);
        $this->assertSame(27, Post::count());

        // 4. Cleanup removes only seeded data, preserves realRating & realPost, and preserves views non-destructively
        $cleanup = $service->cleanup(false);
        $this->assertFalse($cleanup['aborted']);
        $this->assertSame(1, Post::count());
        $this->assertNotNull(Post::find($realPost->id));
        $this->assertNotNull(ComicRating::find($realRating->id));
        $this->assertSame(2, $realRating->fresh()->rating);
        $this->assertSame($seededViews, $comic->fresh()->views_count);
    }

    public function test_cleanup_aborts_safely_when_real_user_interacts_with_seeded_records(): void
    {
        $creator = User::create(['name' => 'Creator', 'email' => 'c2@test.com', 'password' => 'pass']);
        $creator->role = 'creator';
        $creator->is_active = true;
        $creator->save();

        $readers = [];
        for ($i = 1; $i <= 6; $i++) {
            $r = User::create(['name' => "Reader {$i}", 'email' => "r2_{$i}@test.com", 'password' => 'pass']);
            $r->role = 'reader';
            $r->is_active = true;
            $r->save();
            $readers[] = $r;
        }

        $comic = Comic::create([
            'title' => 'Test Comic 2',
            'slug' => 'test-comic-2',
            'author_name' => 'Creator',
            'user_id' => $creator->id,
            'cover_path' => 'comics/covers/test2.webp',
            'views_count' => 10,
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        $service = app(DemoInteractionService::class);
        $service->seed(false);

        $manifest = json_decode((string) Storage::disk('local')->get(DemoInteractionService::MANIFEST_PATH), true);
        $seededPostId = $manifest['post_ids'][0];
        $seededRootCommentId = Comment::whereIn('id', $manifest['comment_ids'])->whereNull('parent_id')->value('id');

        // Simulate real user interactions AFTER seed
        $realComment = Comment::create([
            'user_id' => $readers[0]->id,
            'commentable_type' => 'post',
            'commentable_id' => $seededPostId,
            'parent_id' => null,
            'content' => 'Real user comment on seeded post',
        ]);
        $realReply = Comment::create([
            'user_id' => $readers[1]->id,
            'commentable_type' => 'post',
            'commentable_id' => $seededPostId,
            'parent_id' => $seededRootCommentId,
            'content' => 'Real user reply on seeded comment',
        ]);
        $realLike = Like::firstOrCreate([
            'user_id' => $readers[2]->id,
            'likeable_type' => 'comment',
            'likeable_id' => $seededRootCommentId,
        ]);

        // Cleanup MUST abort instead of deleting or orphaning real interactions
        $cleanup = $service->cleanup(false);
        $this->assertTrue($cleanup['aborted']);
        $this->assertGreaterThan(0, $cleanup['blocking_real_interactions']['real_comments_on_seeded_posts']);
        $this->assertGreaterThan(0, $cleanup['blocking_real_interactions']['real_replies_on_seeded_comments']);
        $this->assertGreaterThan(0, $cleanup['blocking_real_interactions']['real_likes_on_seeded_comments']);

        // Real records and seeded parents remain intact
        $this->assertNotNull(Comment::find($realComment->id));
        $this->assertNotNull(Comment::find($realReply->id));
        $this->assertNotNull(Like::find($realLike->id));
        $this->assertNotNull(Post::find($seededPostId));
    }

    public function test_corrupted_manifest_and_manifest_write_failure_and_cross_object_reply_checks(): void
    {
        $service = app(DemoInteractionService::class);

        // 1. Corrupted manifest throws RuntimeException instead of silently overwriting
        Storage::disk('local')->put(DemoInteractionService::MANIFEST_PATH, '{invalid-json');
        try {
            $service->seed(false);
            $this->fail('Expected RuntimeException for corrupted manifest.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Corrupted demo seed manifest', $e->getMessage());
        }
        Storage::disk('local')->delete(DemoInteractionService::MANIFEST_PATH);

        // 2. Pending manifest from interrupted run blocks new seed
        Storage::disk('local')->put(DemoInteractionService::PENDING_MANIFEST_PATH, json_encode(['post_ids' => []]));
        try {
            $service->seed(false);
            $this->fail('Expected RuntimeException for pending manifest.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Pending demo seed manifest', $e->getMessage());
        }
        Storage::disk('local')->delete(DemoInteractionService::PENDING_MANIFEST_PATH);

        // 3. Cross-object reply detection in validateCommentHierarchy()
        $user = User::create(['name' => 'U', 'email' => 'u3@test.com', 'password' => 'pass']);
        $comic = Comic::create([
            'title' => 'C3',
            'slug' => 'c3',
            'author_name' => 'A',
            'user_id' => $user->id,
            'cover_path' => 'comics/covers/c3.webp',
        ]);
        $post = Post::create(['user_id' => $user->id, 'comic_id' => $comic->id, 'content' => 'P']);
        $parent = Comment::create([
            'user_id' => $user->id,
            'commentable_type' => 'post',
            'commentable_id' => $post->id,
            'content' => 'Root',
        ]);

        // Bypass model hook via DB insert to simulate corrupt cross-object reply
        \Illuminate\Support\Facades\DB::table('comments')->insert([
            'user_id' => $user->id,
            'commentable_type' => 'comic',
            'commentable_id' => $comic->id,
            'parent_id' => $parent->id,
            'content' => 'Cross-object reply',
            'likes_count' => 0,
            'replies_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cross-object reply');
        $service->validateCommentHierarchy();
    }

    public function test_database_rolls_back_when_manifest_write_fails(): void
    {
        $creator = User::create(['name' => 'Creator RB', 'email' => 'crb@test.com', 'password' => 'pass']);
        $creator->role = 'creator';
        $creator->is_active = true;
        $creator->save();

        $comic = Comic::create([
            'title' => 'Rollback Comic',
            'slug' => 'rollback-comic',
            'author_name' => 'Creator RB',
            'user_id' => $creator->id,
            'cover_path' => 'comics/covers/rb.webp',
            'views_count' => 0,
        ]);
        $comic->approval_status = 'approved';
        $comic->save();

        $failingService = new class extends DemoInteractionService {
            protected function writeManifestFile(string $path, array $manifest): void
            {
                throw new \RuntimeException('Simulated disk full error');
            }
        };

        try {
            $failingService->seed(false);
            $this->fail('Expected RuntimeException when manifest write fails.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated disk full error', $e->getMessage());
        }

        // Everything inside DB::transaction must have rolled back
        $this->assertSame(0, Post::count());
        $this->assertSame(0, Comment::count());
        $this->assertSame(0, ComicRating::count());
        $this->assertSame(0, $comic->fresh()->views_count);
    }
}
