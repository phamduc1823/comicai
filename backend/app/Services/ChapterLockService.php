<?php

namespace App\Services;

use App\Models\Chapter;
use App\Models\Comic;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Shared chapter locking boundary ensuring consistent transaction scope,
 * deterministic lock ordering (Comic -> Chapter id ASC -> ChapterImage),
 * and fresh post-lock state re-verification across Creator and Admin flows.
 */
class ChapterLockService
{
    /**
     * Execute callback inside a transaction holding a fresh pessimistic lock on a single Chapter
     * (and optionally its parent Comic first to enforce hierarchical lock ordering).
     *
     * @template TReturn
     *
     * @param  callable(Chapter): TReturn  $callback
     * @return TReturn
     */
    public function withLockedChapter(
        int|string $chapterId,
        callable $callback,
        bool $lockParentComic = false
    ): mixed {
        $run = function () use ($chapterId, $callback, $lockParentComic): mixed {
            $resolvedId = (int) $chapterId;

            if ($lockParentComic) {
                $comicId = Chapter::query()->whereKey($resolvedId)->value('comic_id');
                if ($comicId !== null) {
                    Comic::query()->whereKey((int) $comicId)->lockForUpdate()->first();
                }
            }

            $lockedChapter = Chapter::with(['comic:id,title,slug,user_id,approval_status,status,is_vip'])
                ->whereKey($resolvedId)
                ->lockForUpdate()
                ->firstOrFail();

            return $callback($lockedChapter);
        };

        return DB::transaction($run);
    }

    /**
     * Lock multiple chapters strictly in ascending primary-key (`id ASC`) order
     * using explicit per-ID queries to eliminate deadlock risk across bulk mutations.
     *
     * @template TReturn
     *
     * @param  array<int, int|string>  $chapterIds
     * @param  callable(EloquentCollection<int, Chapter>, list<int>): TReturn  $callback
     * @return TReturn
     */
    public function withLockedChapters(
        array $chapterIds,
        callable $callback,
        bool $lockParentComic = false,
        ?int $comicId = null
    ): mixed {
        $normalizedIds = array_values(array_unique(array_filter(
            array_map('intval', $chapterIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($normalizedIds === []) {
            throw new InvalidArgumentException('Danh sách chapter_ids khóa lock không được rỗng.');
        }

        sort($normalizedIds, SORT_NUMERIC);

        $run = function () use ($normalizedIds, $callback, $lockParentComic, $comicId): mixed {
            if ($lockParentComic && $comicId !== null) {
                Comic::query()->whereKey($comicId)->lockForUpdate()->firstOrFail();
            }

            $locked = new EloquentCollection();
            foreach ($normalizedIds as $cid) {
                $chapter = Chapter::with(['comic:id,title,slug,user_id,approval_status,status,is_vip'])
                    ->whereKey($cid)
                    ->lockForUpdate()
                    ->first();

                if ($chapter !== null) {
                    $locked->push($chapter);
                }
            }

            return $callback($locked, $normalizedIds);
        };

        return DB::transaction($run);
    }
}
