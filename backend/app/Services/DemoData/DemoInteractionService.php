<?php

namespace App\Services\DemoData;

use App\Models\Comic;
use App\Models\ComicRating;
use App\Models\Comment;
use App\Models\Like;
use App\Models\Post;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DemoInteractionService
{
    public const MANIFEST_PATH = 'demo_seed_manifest.json';
    public const PENDING_MANIFEST_PATH = 'demo_seed_manifest.pending.json';

    /**
     * Seed missing demo interactions for approved comics and community posts.
     */
    public function seed(bool $dryRun = false): array
    {
        if (! $dryRun && Storage::disk('local')->exists(self::PENDING_MANIFEST_PATH)) {
            throw new \RuntimeException(
                'Pending demo seed manifest detected from an interrupted run. Run cleanup or inspect storage before seeding again.'
            );
        }

        $manifest = $this->loadManifest();
        if ($manifest === null) {
            $manifest = [
                'batch_id' => (string) Str::uuid(),
                'status' => 'new',
                'comic_views_before' => [],
                'rating_ids' => [],
                'post_ids' => [],
                'comment_ids' => [],
                'like_ids' => [],
            ];
        }

        $approvedComics = Comic::where('approval_status', 'approved')
            ->orderBy('id', 'asc')
            ->get();

        $eligibleUsers = User::where('is_active', true)
            ->whereIn('role', ['reader', 'creator'])
            ->orderBy('id', 'asc')
            ->get();

        $summary = [
            'dry_run' => $dryRun,
            'batch_id' => $manifest['batch_id'],
            'approved_comics_count' => $approvedComics->count(),
            'eligible_users_count' => $eligibleUsers->count(),
            'views_updated' => 0,
            'ratings_created' => 0,
            'comic_comments_created' => 0,
            'posts_created' => 0,
            'post_likes_created' => 0,
            'post_comments_created' => 0,
            'post_replies_created' => 0,
        ];

        if ($approvedComics->isEmpty() || $eligibleUsers->isEmpty()) {
            return $summary;
        }

        $execute = function () use ($approvedComics, $eligibleUsers, $dryRun, &$summary, &$manifest) {
            // 1. Views (50 - 100,000 for approved comics currently < 50)
            foreach ($approvedComics as $comic) {
                if ((int) $comic->views_count < 50) {
                    $summary['views_updated']++;
                    if (! $dryRun) {
                        if (! array_key_exists((string) $comic->id, $manifest['comic_views_before'])) {
                            $manifest['comic_views_before'][(string) $comic->id] = (int) $comic->views_count;
                        }
                        $comic->views_count = random_int(50, 100000);
                        $comic->save();
                    }
                }
            }

            // 2. Ratings (5 - 10 per approved comic, never overwrite existing)
            foreach ($approvedComics as $comic) {
                $existingUserIds = ComicRating::where('comic_id', $comic->id)
                    ->pluck('user_id')
                    ->all();

                $targetRatings = random_int(5, 10);
                $needed = max(0, $targetRatings - count($existingUserIds));

                if ($needed === 0) {
                    continue;
                }

                $candidates = $eligibleUsers->filter(function (User $u) use ($comic, $existingUserIds) {
                    return (int) $u->id !== (int) $comic->user_id
                        && ! in_array($u->id, $existingUserIds, true);
                })->shuffle()->take($needed);

                foreach ($candidates as $user) {
                    $summary['ratings_created']++;
                    if (! $dryRun) {
                        $rating = ComicRating::firstOrCreate(
                            ['comic_id' => $comic->id, 'user_id' => $user->id],
                            ['rating' => random_int(4, 5)]
                        );
                        if ($rating->wasRecentlyCreated) {
                            $manifest['rating_ids'][] = $rating->id;
                        }
                    }
                }
            }

            // 3. Comic comments (3 - 8 per approved comic, including existing)
            $comicCommentTemplates = $this->comicCommentTemplates();
            foreach ($approvedComics as $comic) {
                $existingCount = Comment::where('commentable_type', 'comic')
                    ->where('commentable_id', $comic->id)
                    ->count();
                $targetComments = random_int(3, 8);
                $needed = max(0, $targetComments - $existingCount);

                $createdRoots = [];
                for ($i = 0; $i < $needed; $i++) {
                    $author = $eligibleUsers->random();
                    $summary['comic_comments_created']++;
                    if (! $dryRun) {
                        $comment = Comment::create([
                            'user_id' => $author->id,
                            'commentable_type' => 'comic',
                            'commentable_id' => $comic->id,
                            'parent_id' => null,
                            'content' => $comicCommentTemplates[array_rand($comicCommentTemplates)] . ' (' . $comic->title . ')',
                            'likes_count' => 0,
                            'replies_count' => 0,
                        ]);
                        $manifest['comment_ids'][] = $comment->id;
                        $createdRoots[] = $comment;
                    }
                }

                // Add 1 reply to first created root if needed
                if (! $dryRun && ! empty($createdRoots) && $existingCount + $needed < 8) {
                    $root = $createdRoots[0];
                    $replier = $eligibleUsers->random();
                    $reply = Comment::create([
                        'user_id' => $replier->id,
                        'commentable_type' => 'comic',
                        'commentable_id' => $comic->id,
                        'parent_id' => $root->id,
                        'content' => 'Đồng ý với bạn luôn, bộ này đọc cuốn thật sự!',
                        'likes_count' => 0,
                        'replies_count' => 0,
                    ]);
                    $manifest['comment_ids'][] = $reply->id;
                    $summary['comic_comments_created']++;
                }
            }

            // 4. Community posts (exact total 27 posts)
            $existingPostsCount = Post::count();
            $postsNeeded = max(0, 27 - $existingPostsCount);
            $postTemplates = $this->communityPostTemplates();

            for ($i = 0; $i < $postsNeeded; $i++) {
                $author = $eligibleUsers->random();
                $comic = $approvedComics->random();
                $template = $postTemplates[$i % count($postTemplates)];
                $summary['posts_created']++;

                if (! $dryRun) {
                    $post = Post::create([
                        'user_id' => $author->id,
                        'comic_id' => $comic->id,
                        'content' => str_replace('{comic}', $comic->title, $template),
                        'image_path' => null,
                        'likes_count' => 0,
                        'comments_count' => 0,
                    ]);
                    $manifest['post_ids'][] = $post->id;
                }
            }

            // 5. Post likes (5 - 19 per post, capped by eligibleUsers count) & Post comments (3 - 15)
            $allPosts = $dryRun ? collect() : Post::orderBy('id', 'asc')->get();
            if ($dryRun) {
                $simulatedPosts = max($existingPostsCount, 27);
                $summary['post_likes_created'] = $simulatedPosts * min(10, $eligibleUsers->count());
                $summary['post_comments_created'] = $simulatedPosts * 5;
                $summary['post_replies_created'] = $simulatedPosts * 2;
                return;
            }

            $postCommentTemplates = $this->postCommentTemplates();
            $replyTemplates = $this->replyTemplates();

            foreach ($allPosts as $post) {
                // Likes
                $existingLikerIds = Like::where('likeable_type', 'post')
                    ->where('likeable_id', $post->id)
                    ->pluck('user_id')
                    ->all();
                $maxPossibleLikes = $eligibleUsers->count();
                $minLikes = min(5, $maxPossibleLikes);
                $maxLikes = min(19, $maxPossibleLikes);
                $targetLikes = $maxLikes > 0 ? random_int($minLikes, $maxLikes) : 0;
                $likesNeeded = max(0, $targetLikes - count($existingLikerIds));

                $likers = $eligibleUsers->filter(fn (User $u) => ! in_array($u->id, $existingLikerIds, true))
                    ->shuffle()
                    ->take($likesNeeded);

                foreach ($likers as $liker) {
                    $like = Like::firstOrCreate([
                        'user_id' => $liker->id,
                        'likeable_type' => 'post',
                        'likeable_id' => $post->id,
                    ]);
                    if ($like->wasRecentlyCreated) {
                        $manifest['like_ids'][] = $like->id;
                        $summary['post_likes_created']++;
                    }
                }

                // Comments & Replies
                $existingCommentsCount = Comment::where('commentable_type', 'post')
                    ->where('commentable_id', $post->id)
                    ->count();
                $targetComments = random_int(3, 15);
                $commentsNeeded = max(0, $targetComments - $existingCommentsCount);

                $rootCount = (int) ceil($commentsNeeded * 0.65);
                $replyCount = max(0, $commentsNeeded - $rootCount);

                $roots = Comment::where('commentable_type', 'post')
                    ->where('commentable_id', $post->id)
                    ->whereNull('parent_id')
                    ->get()
                    ->all();

                for ($c = 0; $c < $rootCount; $c++) {
                    $commenter = $eligibleUsers->random();
                    $root = Comment::create([
                        'user_id' => $commenter->id,
                        'commentable_type' => 'post',
                        'commentable_id' => $post->id,
                        'parent_id' => null,
                        'content' => $postCommentTemplates[array_rand($postCommentTemplates)],
                        'likes_count' => 0,
                        'replies_count' => 0,
                    ]);
                    $manifest['comment_ids'][] = $root->id;
                    $roots[] = $root;
                    $summary['post_comments_created']++;
                }

                if (! empty($roots)) {
                    for ($r = 0; $r < $replyCount; $r++) {
                        $parent = $roots[array_rand($roots)];
                        $replier = $eligibleUsers->random();
                        $reply = Comment::create([
                            'user_id' => $replier->id,
                            'commentable_type' => 'post',
                            'commentable_id' => $post->id,
                            'parent_id' => $parent->id,
                            'content' => $replyTemplates[array_rand($replyTemplates)],
                            'likes_count' => 0,
                            'replies_count' => 0,
                        ]);
                        $manifest['comment_ids'][] = $reply->id;
                        $summary['post_replies_created']++;
                    }
                }
            }

            $this->validateCommentHierarchy();
            $this->reconcileCounters();

            $manifest['status'] = 'pending';
            $manifest['updated_at'] = now()->toIso8601String();
            $this->writeManifestFile(self::PENDING_MANIFEST_PATH, $manifest);
        };

        if ($dryRun) {
            $execute();
        } else {
            DB::transaction($execute);

            // Transaction committed successfully; promote pending manifest to committed
            $manifest['status'] = 'committed';
            $manifest['updated_at'] = now()->toIso8601String();
            $this->writeManifestFile(self::MANIFEST_PATH, $manifest);
            Storage::disk('local')->delete(self::PENDING_MANIFEST_PATH);
        }

        return $summary;
    }

    /**
     * Cleanup ONLY records created by demo seeding manifest and reconcile counters.
     * Aborts safely if real user interactions are attached to seeded posts or comments,
     * and preserves comic views_count non-destructively.
     */
    public function cleanup(bool $dryRun = false): array
    {
        $isPendingRecovery = false;
        $manifest = $this->loadManifest();

        if ($manifest === null && Storage::disk('local')->exists(self::PENDING_MANIFEST_PATH)) {
            $manifest = $this->decodeManifestFile(self::PENDING_MANIFEST_PATH);
            $isPendingRecovery = true;
        }

        if (! $manifest) {
            return [
                'dry_run' => $dryRun,
                'manifest_found' => false,
                'aborted' => false,
                'deleted_likes' => 0,
                'deleted_comments' => 0,
                'deleted_posts' => 0,
                'deleted_ratings' => 0,
                'views_preserved_count' => 0,
            ];
        }

        $likeIds = $manifest['like_ids'] ?? [];
        $commentIds = $manifest['comment_ids'] ?? [];
        $postIds = $manifest['post_ids'] ?? [];
        $ratingIds = $manifest['rating_ids'] ?? [];

        $blocking = $this->detectBlockingRealInteractions($postIds, $commentIds, $likeIds);
        $hasBlocking = array_sum($blocking) > 0;

        $stats = [
            'dry_run' => $dryRun,
            'manifest_found' => true,
            'pending_recovery' => $isPendingRecovery,
            'aborted' => $hasBlocking,
            'blocking_real_interactions' => $blocking,
            'deleted_likes' => $hasBlocking ? 0 : count($likeIds),
            'deleted_comments' => $hasBlocking ? 0 : count($commentIds),
            'deleted_posts' => $hasBlocking ? 0 : count($postIds),
            'deleted_ratings' => $hasBlocking ? 0 : count($ratingIds),
            'views_preserved_count' => count($manifest['comic_views_before'] ?? []),
        ];

        if ($dryRun || $hasBlocking) {
            return $stats;
        }

        DB::transaction(function () use ($likeIds, $commentIds, $postIds, $ratingIds) {
            if (! empty($likeIds)) {
                Like::whereIn('id', $likeIds)->delete();
            }

            if (! empty($commentIds)) {
                // Delete replies first, then root comments
                Comment::whereIn('id', $commentIds)->whereNotNull('parent_id')->delete();
                Comment::whereIn('id', $commentIds)->whereNull('parent_id')->delete();
            }

            if (! empty($postIds)) {
                Post::whereIn('id', $postIds)->delete();
            }

            if (! empty($ratingIds)) {
                ComicRating::whereIn('id', $ratingIds)->delete();
            }

            // Note: comics.views_count is intentionally preserved (non-destructive) because
            // the schema cannot separate post-seed real user views from seeded views.

            $this->validateCommentHierarchy();
            $this->reconcileCounters();
        });

        Storage::disk('local')->delete(self::MANIFEST_PATH);
        Storage::disk('local')->delete(self::PENDING_MANIFEST_PATH);

        return $stats;
    }

    /**
     * Detect any real (non-manifest) user interactions attached to seeded posts or comments.
     */
    protected function detectBlockingRealInteractions(array $postIds, array $commentIds, array $likeIds): array
    {
        $realRepliesOnSeededComments = 0;
        if (! empty($commentIds)) {
            $q = Comment::whereIn('parent_id', $commentIds);
            $q->whereNotIn('id', $commentIds);
            $realRepliesOnSeededComments = $q->count();
        }

        $realCommentsOnSeededPosts = 0;
        if (! empty($postIds)) {
            $q = Comment::where('commentable_type', 'post')->whereIn('commentable_id', $postIds);
            if (! empty($commentIds)) {
                $q->whereNotIn('id', $commentIds);
            }
            $realCommentsOnSeededPosts = $q->count();
        }

        $realLikesOnSeededPosts = 0;
        if (! empty($postIds)) {
            $q = Like::where('likeable_type', 'post')->whereIn('likeable_id', $postIds);
            if (! empty($likeIds)) {
                $q->whereNotIn('id', $likeIds);
            }
            $realLikesOnSeededPosts = $q->count();
        }

        $realLikesOnSeededComments = 0;
        if (! empty($commentIds)) {
            $q = Like::where('likeable_type', 'comment')->whereIn('likeable_id', $commentIds);
            if (! empty($likeIds)) {
                $q->whereNotIn('id', $likeIds);
            }
            $realLikesOnSeededComments = $q->count();
        }

        return [
            'real_replies_on_seeded_comments' => $realRepliesOnSeededComments,
            'real_comments_on_seeded_posts' => $realCommentsOnSeededPosts,
            'real_likes_on_seeded_posts' => $realLikesOnSeededPosts,
            'real_likes_on_seeded_comments' => $realLikesOnSeededComments,
        ];
    }

    /**
     * Validate comment parent/reply integrity before counter reconciliation.
     * Ensures parent exists, same commentable_type/id, no self-reference, and max 2 levels (no cycle).
     */
    public function validateCommentHierarchy(): void
    {
        $selfRefs = DB::table('comments')
            ->whereNotNull('parent_id')
            ->whereColumn('parent_id', 'id')
            ->count();

        if ($selfRefs > 0) {
            throw new \RuntimeException("Comment hierarchy violation: {$selfRefs} self-referencing comment(s) detected.");
        }

        $replies = DB::table('comments')
            ->whereNotNull('parent_id')
            ->get(['id', 'parent_id', 'commentable_type', 'commentable_id']);

        if ($replies->isEmpty()) {
            return;
        }

        $parentIds = $replies->pluck('parent_id')->unique()->all();
        $parents = DB::table('comments')
            ->whereIn('id', $parentIds)
            ->get(['id', 'parent_id', 'commentable_type', 'commentable_id'])
            ->keyBy('id');

        foreach ($replies as $reply) {
            $parent = $parents->get($reply->parent_id);
            if (! $parent) {
                throw new \RuntimeException("Comment hierarchy violation: orphan reply #{$reply->id} missing parent #{$reply->parent_id}.");
            }
            if ($parent->parent_id !== null) {
                throw new \RuntimeException("Comment hierarchy violation: reply #{$reply->id} exceeds 2 levels or forms cycle via parent #{$parent->id}.");
            }
            if ($parent->commentable_type !== $reply->commentable_type || (int) $parent->commentable_id !== (int) $reply->commentable_id) {
                throw new \RuntimeException("Comment hierarchy violation: cross-object reply #{$reply->id} does not match parent #{$parent->id}.");
            }
        }
    }

    /**
     * Reconcile posts.likes_count, posts.comments_count, comments.replies_count, comments.likes_count.
     */
    public function reconcileCounters(): void
    {
        DB::statement("
            UPDATE posts
            SET likes_count = (
                SELECT COUNT(*) FROM likes
                WHERE likes.likeable_type = 'post' AND likes.likeable_id = posts.id
            ),
            comments_count = (
                SELECT COUNT(*) FROM comments
                WHERE comments.commentable_type = 'post' AND comments.commentable_id = posts.id
            )
        ");

        DB::statement("
            UPDATE comments
            SET likes_count = (
                SELECT COUNT(*) FROM likes
                WHERE likes.likeable_type = 'comment' AND likes.likeable_id = comments.id
            )
        ");

        // SQLite/MySQL safe two-step replies_count update
        $replyCounts = DB::table('comments')
            ->selectRaw('parent_id, COUNT(*) as cnt')
            ->whereNotNull('parent_id')
            ->groupBy('parent_id')
            ->pluck('cnt', 'parent_id');

        DB::table('comments')->update(['replies_count' => 0]);
        foreach ($replyCounts as $parentId => $cnt) {
            DB::table('comments')->where('id', $parentId)->update(['replies_count' => (int) $cnt]);
        }
    }

    protected function loadManifest(): ?array
    {
        if (! Storage::disk('local')->exists(self::MANIFEST_PATH)) {
            return null;
        }

        return $this->decodeManifestFile(self::MANIFEST_PATH);
    }

    protected function decodeManifestFile(string $path): array
    {
        $raw = (string) Storage::disk('local')->get($path);
        $decoded = json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            throw new \RuntimeException("Corrupted demo seed manifest at {$path}: " . json_last_error_msg());
        }

        return $decoded;
    }

    protected function writeManifestFile(string $path, array $manifest): void
    {
        $manifest['rating_ids'] = array_values(array_unique($manifest['rating_ids'] ?? []));
        $manifest['post_ids'] = array_values(array_unique($manifest['post_ids'] ?? []));
        $manifest['comment_ids'] = array_values(array_unique($manifest['comment_ids'] ?? []));
        $manifest['like_ids'] = array_values(array_unique($manifest['like_ids'] ?? []));

        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new \RuntimeException('Failed to encode demo seed manifest JSON.');
        }

        $written = Storage::disk('local')->put($path, $encoded);
        if ($written === false) {
            throw new \RuntimeException("Failed to write demo seed manifest file: {$path}");
        }
    }

    protected function comicCommentTemplates(): array
    {
        return [
            'Cốt truyện càng về sau càng cuốn, nét vẽ rất có hồn.',
            'Nhân vật chính phát triển tâm lý hợp lý, đọc một mạch không dứt ra được.',
            'Tình tiết chương mới quá bất ngờ, hóng tác giả ra chương tiếp theo!',
            'Nhịp truyện vừa phải, hài hước xen lẫn cao trào rất đã.',
            'Mình rất thích cách xây dựng thế giới trong bộ này, cực kỳ chi tiết.',
        ];
    }

    protected function communityPostTemplates(): array
    {
        return [
            'Vừa cày xong bộ {comic}, thật sự ấn tượng với cách xây dựng nhân vật và cốt truyện!',
            'Có ai đang theo dõi {comic} giống mình không? Chương mới nhất plot twist đỉnh quá.',
            'Góc đề cử: Nếu bạn thích thể loại lôi cuốn, nhất định phải thử đọc {comic} trên BlueToon nhé.',
            'Cảm nhận cá nhân sau khi đọc {comic}: nét vẽ đẹp, lời thoại tự nhiên và rất cảm xúc.',
            'Thảo luận nhẹ về diễn biến tiếp theo của {comic} — mọi người đoán xem nhân vật chính sẽ làm gì?',
            'Cuối tuần thư giãn cùng {comic}, đọc lại từ đầu vẫn thấy hay như lần đầu.',
        ];
    }

    protected function postCommentTemplates(): array
    {
        return [
            'Chuẩn luôn bạn ơi, bộ này mình cũng theo dõi từ những chương đầu tiên.',
            'Nét vẽ càng ngày càng lên tay, đọc rất đã mắt.',
            'Cảm ơn bạn đã chia sẻ, để mình thêm vào tủ sách đọc thử!',
            'Đoạn cao trào vừa rồi làm mình nổi da gà luôn.',
            'Mong tác giả giữ vững phong độ ra chương đều đặn.',
        ];
    }

    protected function replyTemplates(): array
    {
        return [
            'Mình cũng thấy vậy, đoạn đó thực sự rất đáng nhớ!',
            'Bạn đọc tới chương mới nhất chưa? Còn bất ngờ hơn nữa đó.',
            'Đúng rồi, nhân vật phụ bộ này cũng được xây dựng rất tốt.',
        ];
    }
}
