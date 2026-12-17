<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCreatorComicRequest;
use App\Http\Requests\UpdateCreatorComicRequest;
use App\Http\Resources\CreatorComicResource;
use App\Models\Chapter;
use App\Models\ChapterImage;
use App\Models\Comic;
use App\Services\ChapterLockService;
use App\Services\NotificationService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CreatorComicController extends Controller
{
    use AuthorizesRequests;
    /**
     * Display a listing of comics in Creator Studio.
     * - Creator: strictly filtered to comics owned by the authenticated user.
     * - Admin: authorized to view all comics across the platform for management.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Comic::class);

        $user = $request->user();
        $query = Comic::query();

        // Scope query to owner for creators; admins can view all comics
        if ($user->role !== 'admin') {
            $query->where('user_id', $user->id);
        }

        $query->with([
            'genres:id,name,slug',
            'tags:id,name,slug',
            'user:id,name,avatar_path',
        ])->withCount([
            'chapters',
            'chapters as published_chapters_count' => function ($q) {
                $q->where('status', 'published');
            },
        ]);

        // Optional filter by approval_status
        if ($request->filled('approval_status')) {
            $query->where('approval_status', $request->input('approval_status'));
        }

        // Optional filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Optional search query
        if ($request->filled('q')) {
            $escaped = addcslashes($request->input('q'), '%_\\');
            $searchTerm = "%{$escaped}%";
            $query->where(function ($q) use ($searchTerm) {
                $q->whereRaw('title LIKE ? ESCAPE ?', [$searchTerm, '\\'])
                  ->orWhereRaw('author_name LIKE ? ESCAPE ?', [$searchTerm, '\\']);
            });
        }

        $query->orderBy('updated_at', 'desc')->orderBy('id', 'desc');

        $perPage = min(max($request->integer('per_page', 15), 1), 50);
        $comics = $query->paginate($perPage);

        return CreatorComicResource::collection($comics);
    }

    /**
     * Store a newly created comic in draft state with cover upload.
     */
    public function store(StoreCreatorComicRequest $request): JsonResponse
    {
        $this->authorize('create', Comic::class);

        $validated = $request->validated();
        $user = $request->user();

        // 1. Generate a collision-free slug from title
        $baseSlug = Str::slug($validated['title']);
        if ($baseSlug === '') {
            $baseSlug = 'comic-' . Str::lower(Str::random(8));
        }
        $slug = $baseSlug;
        $counter = 1;
        while (Comic::where('slug', $slug)->exists()) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        // 2. Upload cover with randomized filename
        $file = $request->file('cover');
        $extension = $file->guessExtension() ?: 'webp';
        $filename = Str::random(40) . '.' . $extension;
        $coverPath = $file->storeAs('comics/covers', $filename, 'public');

        try {
            $comic = DB::transaction(function () use ($validated, $user, $slug, $coverPath) {
                $comic = new Comic();
                $comic->title = $validated['title'];
                $comic->slug = $slug;
                $comic->author_name = $validated['author_name'];
                $comic->user_id = $user->id; // Enforce owner from authenticated user
                $comic->cover_path = $coverPath;
                $comic->description = $validated['description'] ?? null;
                $comic->alternative_titles = $validated['alternative_titles'] ?? null;
                $comic->age_rating = $validated['age_rating'] ?? '13+';
                $comic->status = $validated['status'] ?? 'ongoing';
                $comic->approval_status = 'draft'; // Strictly draft on creation

                $isVip = array_key_exists('is_vip', $validated)
                    ? filter_var($validated['is_vip'], FILTER_VALIDATE_BOOLEAN)
                    : false;
                $minPrice = (int) config('vip.comic_pricing.min_price', 10);
                $maxPrice = (int) config('vip.comic_pricing.max_price', 500);
                $price = $isVip ? (int) ($validated['price'] ?? $minPrice) : 0;
                if ($isVip) {
                    $price = max($minPrice, min($maxPrice, $price));
                }

                $comic->is_vip = $isVip;
                $comic->price = $price;
                $comic->approved_by = null;
                $comic->approved_at = null;
                $comic->rejection_reason = null;
                $comic->pending_changes = null;
                $comic->views_count = 0;
                $comic->follows_count = 0;
                $comic->is_featured = false;
                $comic->copyright_confirmed_at = now();
                $comic->copyright_policy_version = config('legal.copyright_policy_version');
                $comic->save();

                if (! empty($validated['genres'])) {
                    $comic->genres()->sync($validated['genres']);
                }
                if (! empty($validated['tags'])) {
                    $comic->tags()->sync($validated['tags']);
                }

                return $comic;
            });
        } catch (\Throwable $e) {
            // Roll back uploaded file if transaction fails
            Storage::disk('public')->delete($coverPath);
            throw $e;
        }

        $comic->load(['genres', 'tags', 'user:id,name,avatar_path']);

        return response()->json([
            'status' => 'success',
            'message' => 'Tạo bộ truyện mới thành công.',
            'data' => new CreatorComicResource($comic),
        ], 201);
    }

    /**
     * Display the specified comic details for Creator Studio.
     */
    public function show(int|string $id): JsonResponse
    {
        $comic = Comic::with([
            'genres',
            'tags',
            'user:id,name,avatar_path',
            'approver:id,name',
        ])->withCount([
            'chapters',
            'chapters as published_chapters_count' => function ($q) {
                $q->where('status', 'published');
            },
        ])->findOrFail($id);

        $this->authorize('view', $comic);

        return response()->json([
            'status' => 'success',
            'data' => new CreatorComicResource($comic),
        ]);
    }

    /**
     * Update the specified comic in Creator Studio.
     * - Draft / Rejected: updates fields directly.
     * - Approved: critical changes are saved into pending_changes for admin review.
     * - Pending: editing is locked until review completes or is cancelled.
     */
    public function update(UpdateCreatorComicRequest $request, int|string $id): JsonResponse
    {
        $comic = Comic::with(['genres', 'tags', 'user:id,name,avatar_path', 'approver:id,name'])->findOrFail($id);
        $this->authorize('update', $comic);

        $user = $request->user();
        $validated = $request->validated();

        // Preliminary fast-fail checks before processing file uploads
        if ($comic->approval_status === 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Không thể chỉnh sửa bộ truyện khi đang trong quá trình chờ duyệt.',
            ], 403);
        }

        if ($comic->approval_status === 'approved' && $comic->pending_changes !== null) {
            return response()->json([
                'status' => 'error',
                'message' => 'Bộ truyện đang có bản chỉnh sửa chờ duyệt. Bạn không thể gửi bản sửa đổi mới cho đến khi bản hiện tại được xử lý hoặc bị hủy.',
            ], 422);
        }

        $newCoverPath = null;
        $oldCoverPath = null;

        if ($request->hasFile('cover')) {
            $file = $request->file('cover');
            $extension = $file->guessExtension() ?: 'webp';
            $filename = Str::random(40) . '.' . $extension;
            $newCoverPath = $file->storeAs('comics/covers', $filename, 'public');
        }

        $statusError = null;
        $isApprovedBranch = false;

        try {
            DB::transaction(function () use (
                $id,
                $user,
                $validated,
                $newCoverPath,
                &$comic,
                &$oldCoverPath,
                &$statusError,
                &$isApprovedBranch
            ) {
                $locked = Comic::with(['genres', 'tags'])->where('id', $id)->lockForUpdate()->firstOrFail();

                // 1. Re-verify ownership on the locked record (creators can only update own comic)
                if ($user->role !== 'admin' && (int) $locked->user_id !== (int) $user->id) {
                    $statusError = [
                        'status' => 403,
                        'message' => 'Hành động không được phép.',
                    ];
                    return;
                }

                // 2. Re-verify pending status on the locked record
                if ($locked->approval_status === 'pending') {
                    $statusError = [
                        'status' => 403,
                        'message' => 'Không thể chỉnh sửa bộ truyện khi đang trong quá trình chờ duyệt.',
                    ];
                    return;
                }

                // 3. Branch A: Comic is APPROVED
                if ($locked->approval_status === 'approved') {
                    if ($locked->pending_changes !== null) {
                        $statusError = [
                            'status' => 422,
                            'message' => 'Bộ truyện đang có bản chỉnh sửa chờ duyệt. Bạn không thể gửi bản sửa đổi mới cho đến khi bản hiện tại được xử lý hoặc bị hủy.',
                        ];
                        return;
                    }

                    $isApprovedBranch = true;

                    // Queue all editable metadata changes into pending_changes for admin diff & approval:
                    $genreIds = isset($validated['genres']) && is_array($validated['genres'])
                        ? array_values(array_unique(array_map('intval', $validated['genres'])))
                        : $locked->genres->pluck('id')->map(fn ($id) => (int) $id)->all();

                    $tagIds = isset($validated['tags']) && is_array($validated['tags'])
                        ? array_values(array_unique(array_map('intval', $validated['tags'])))
                        : $locked->tags->pluck('id')->map(fn ($id) => (int) $id)->all();

                    $minPrice = (int) config('vip.comic_pricing.min_price', 10);
                    $maxPrice = (int) config('vip.comic_pricing.max_price', 500);

                    $isVip = array_key_exists('is_vip', $validated)
                        ? filter_var($validated['is_vip'], FILTER_VALIDATE_BOOLEAN)
                        : (bool) $locked->is_vip;

                    $price = array_key_exists('price', $validated)
                        ? (int) $validated['price']
                        : (int) ($locked->price ?? $minPrice);

                    $finalPrice = $isVip ? max($minPrice, min($maxPrice, $price)) : 0;

                    $locked->pending_changes = [
                        'title' => $validated['title'] ?? $locked->title,
                        'alternative_titles' => array_key_exists('alternative_titles', $validated)
                            ? $validated['alternative_titles']
                            : $locked->alternative_titles,
                        'author_name' => $validated['author_name'] ?? $locked->author_name,
                        'description' => array_key_exists('description', $validated) ? $validated['description'] : $locked->description,
                        'cover_path' => $newCoverPath ?? $locked->cover_path,
                        'age_rating' => $validated['age_rating'] ?? $locked->age_rating,
                        'status' => $validated['status'] ?? $locked->status,
                        'is_vip' => $isVip,
                        'price' => $finalPrice,
                        'genres' => $genreIds,
                        'tags' => $tagIds,
                        'submitted_at' => now()->toIso8601String(),
                    ];

                    $locked->save();
                    $comic = $locked;
                    return;
                }

                // 4. Branch B: Comic is in 'draft' or 'rejected'
                $minPrice = (int) config('vip.comic_pricing.min_price', 10);
                $maxPrice = (int) config('vip.comic_pricing.max_price', 500);

                if (isset($validated['title'])) {
                    $locked->title = $validated['title'];
                }
                if (isset($validated['author_name'])) {
                    $locked->author_name = $validated['author_name'];
                }
                if (array_key_exists('description', $validated)) {
                    $locked->description = $validated['description'];
                }
                if (array_key_exists('alternative_titles', $validated)) {
                    $locked->alternative_titles = $validated['alternative_titles'];
                }
                if (isset($validated['age_rating'])) {
                    $locked->age_rating = $validated['age_rating'];
                }
                if (array_key_exists('is_vip', $validated)) {
                    $locked->is_vip = filter_var($validated['is_vip'], FILTER_VALIDATE_BOOLEAN);
                    if (! $locked->is_vip) {
                        $locked->price = 0;
                    } elseif (isset($validated['price'])) {
                        $locked->price = max($minPrice, min($maxPrice, (int) $validated['price']));
                    } else {
                        $locked->price = max($minPrice, min($maxPrice, (int) ($locked->price ?: $minPrice)));
                    }
                } elseif (isset($validated['price']) && $locked->is_vip) {
                    $locked->price = max($minPrice, min($maxPrice, (int) $validated['price']));
                }
                if (isset($validated['status'])) {
                    $locked->status = $validated['status'];
                }
                if ($newCoverPath) {
                    $oldCoverPath = $locked->cover_path;
                    $locked->cover_path = $newCoverPath;
                }

                $locked->save();

                if (isset($validated['genres'])) {
                    $locked->genres()->sync($validated['genres']);
                }
                if (isset($validated['tags'])) {
                    $locked->tags()->sync($validated['tags']);
                }

                $comic = $locked;
            });
        } catch (\Throwable $e) {
            if ($newCoverPath) {
                Storage::disk('public')->delete($newCoverPath);
            }
            throw $e;
        }

        if ($statusError !== null) {
            if ($newCoverPath) {
                Storage::disk('public')->delete($newCoverPath);
            }
            return response()->json([
                'status' => 'error',
                'message' => $statusError['message'],
            ], $statusError['status']);
        }

        // Delete old uploaded cover if superseded in Branch B (draft/rejected)
        if (! $isApprovedBranch && $oldCoverPath && $newCoverPath && str_starts_with($oldCoverPath, 'comics/covers/')) {
            Storage::disk('public')->delete($oldCoverPath);
        }

        $comic->load(['genres', 'tags', 'user:id,name,avatar_path', 'approver:id,name']);

        if ($isApprovedBranch) {
            $creator = $request->user();
            if ($creator && $comic->pending_changes !== null) {
                try {
                    $batchKey = $comic->pending_changes['submitted_at'] ?? (string) time();
                    app(NotificationService::class)->notifyComicChangesSubmitted($comic, $creator, $batchKey);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Bản chỉnh sửa quan trọng đã được gửi vào hàng đợi duyệt của Quản trị viên.',
                'data' => new CreatorComicResource($comic),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cập nhật bộ truyện thành công.',
            'data' => new CreatorComicResource($comic),
        ]);
    }

    /**
     * Submit a draft or rejected comic for admin review.
     * CAI-ADMIN-03: Supports selecting optional chapters to submit alongside the comic.
     */
    public function submitReview(
        Request $request,
        int|string $id,
        NotificationService $notificationService,
        ChapterLockService $lockService,
    ): JsonResponse {
        $comic = Comic::with(['genres', 'tags', 'user:id,name,avatar_path', 'approver:id,name'])->findOrFail($id);
        $this->authorize('submitReview', $comic);

        // Pre-condition: required fields must be populated
        if (empty($comic->title) || empty($comic->author_name) || empty($comic->cover_path) || $comic->genres->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Bộ truyện phải có đầy đủ tiêu đề, tên tác giả, ảnh bìa và ít nhất một thể loại trước khi gửi duyệt.',
            ], 422);
        }

        $validated = $request->validate([
            'chapter_ids' => ['nullable', 'array'],
            'chapter_ids.*' => ['integer', 'distinct'],
        ]);

        $selectedChapterIds = ! empty($validated['chapter_ids'])
            ? array_values(array_unique(array_map('intval', $validated['chapter_ids'])))
            : [];

        $isResubmission = false;
        $chapterValidationError = null;
        $submittedChapterIds = [];

        DB::transaction(function () use (
            $comic,
            $selectedChapterIds,
            $lockService,
            &$isResubmission,
            &$chapterValidationError,
            &$submittedChapterIds,
        ): void {
            $lockedComic = Comic::with(['genres', 'tags'])->where('id', $comic->id)->lockForUpdate()->firstOrFail();
            $this->authorize('submitReview', $lockedComic);

            if (empty($lockedComic->title) || empty($lockedComic->author_name) || empty($lockedComic->cover_path) || $lockedComic->genres->isEmpty()) {
                $chapterValidationError = 'Bộ truyện phải có đầy đủ tiêu đề, tên tác giả, ảnh bìa và ít nhất một thể loại trước khi gửi duyệt.';

                return;
            }

            $isResubmission = $lockedComic->approval_status === 'rejected' || ! empty($lockedComic->rejection_reason);

            if ($selectedChapterIds !== []) {
                $lockService->withLockedChapters(
                    $selectedChapterIds,
                    function ($lockedChapters, array $sortedIds) use (
                        $lockedComic,
                        &$chapterValidationError,
                        &$submittedChapterIds
                    ): void {
                        if ($lockedChapters->count() !== count($sortedIds)) {
                            $chapterValidationError = 'Một hoặc nhiều chương được chọn không tồn tại.';

                            return;
                        }

                        foreach ($lockedChapters as $chapter) {
                            if ((int) $chapter->comic_id !== (int) $lockedComic->id) {
                                $chapterValidationError = 'Một hoặc nhiều chương không thuộc bộ truyện này.';

                                return;
                            }

                            $chapNum = rtrim(rtrim((string) $chapter->chapter_number, '0'), '.');
                            if (! in_array($chapter->status, ['draft', 'rejected'], true)) {
                                $chapterValidationError = "Chỉ có thể gửi duyệt các chương ở trạng thái bản nháp hoặc bị từ chối (Chương #{$chapNum} đang ở trạng thái '{$chapter->status}').";

                                return;
                            }

                            $imgs = $chapter->images()->orderBy('page_number')->orderBy('id')->get();
                            if ($imgs->isEmpty()) {
                                $chapterValidationError = "Chương #{$chapNum} phải có ít nhất một ảnh trước khi gửi duyệt.";

                                return;
                            }
                        }

                        foreach ($lockedChapters as $chapter) {
                            $chapter->status = 'pending';
                            $chapter->rejection_reason = null;
                            $chapter->save();

                            $submittedChapterIds[] = (int) $chapter->id;
                        }
                    }
                );

                if ($chapterValidationError !== null) {
                    return;
                }
            }

            $lockedComic->approval_status = 'pending';
            $lockedComic->rejection_reason = null;
            $lockedComic->save();
        });

        if ($chapterValidationError !== null) {
            return response()->json([
                'status' => 'error',
                'message' => $chapterValidationError,
            ], 422);
        }

        $comic->refresh();
        $submittedCount = count($submittedChapterIds);

        // Notify admins with consolidated notification per comic submission batch
        $creator = $request->user();
        if ($creator) {
            $batchKey = (string) Str::uuid();
            $notificationService->notifyComicSubmittedForReview(
                $comic,
                $creator,
                $submittedCount,
                $isResubmission,
                $batchKey
            );
        }

        $message = $submittedCount > 0
            ? "Gửi duyệt bộ truyện cùng {$submittedCount} chương thành công."
            : 'Gửi duyệt bộ truyện thành công.';

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => new CreatorComicResource($comic),
            'meta' => [
                'submitted_chapters_count' => $submittedCount,
            ],
        ]);
    }

    /**
     * Withdraw/cancel review request, moving comic from pending back to draft.
     */
    public function cancelReview(int|string $id): JsonResponse
    {
        $comic = Comic::with(['genres', 'tags', 'user:id,name,avatar_path', 'approver:id,name'])->findOrFail($id);
        $this->authorize('cancelReview', $comic);

        $comic->approval_status = 'draft';
        $comic->save();

        // Dismiss pending admin review notifications
        app(\App\Services\NotificationService::class)->dismissPendingReviewsForComic($comic);

        return response()->json([
            'status' => 'success',
            'message' => 'Rút yêu cầu duyệt bộ truyện thành công.',
            'data' => new CreatorComicResource($comic),
        ]);
    }

    /**
     * Delete a draft or rejected comic.
     */
    public function destroy(
        int|string $id,
        ChapterLockService $lockService,
    ): JsonResponse {
        $comic = Comic::findOrFail($id);
        $this->authorize('delete', $comic);

        DB::transaction(function () use ($comic, $lockService): void {
            $lockedComic = Comic::where('id', $comic->id)->lockForUpdate()->firstOrFail();
            $this->authorize('delete', $lockedComic);

            $chapterIds = Chapter::where('comic_id', $lockedComic->id)
                ->orderBy('id', 'asc')
                ->pluck('id')
                ->map(static fn ($cid): int => (int) $cid)
                ->all();

            $imagePaths = [];
            if ($chapterIds !== []) {
                $lockService->withLockedChapters(
                    $chapterIds,
                    function ($lockedChapters) use (&$imagePaths): void {
                        $lockedIds = $lockedChapters->pluck('id')->all();
                        if ($lockedIds !== []) {
                            $imagePaths = ChapterImage::whereIn('chapter_id', $lockedIds)
                                ->pluck('image_path')
                                ->filter(static fn ($p): bool => is_string($p) && $p !== '')
                                ->values()
                                ->all();
                        }
                    }
                );
            }

            $coverPath = $lockedComic->cover_path;
            $lockedComic->delete();

            DB::afterCommit(static function () use ($chapterIds, $imagePaths, $coverPath): void {
                self::deleteChapterImageFiles($chapterIds, $imagePaths);
                if ($coverPath && str_starts_with($coverPath, 'comics/covers/')) {
                    Storage::disk('public')->delete($coverPath);
                }
            });
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Xóa bộ truyện thành công.',
        ]);
    }

    /**
     * Remove the page files of chapters that were deleted with their comic. A file still referenced by a
     * surviving ChapterImage row is kept, and a chapter folder is removed only once it is empty.
     *
     * @param  array<int, int>  $chapterIds
     * @param  array<int, string>  $imagePaths
     */
    private static function deleteChapterImageFiles(array $chapterIds, array $imagePaths): void
    {
        $storage = Storage::disk('public');

        foreach (array_unique($imagePaths) as $path) {
            if (str_starts_with($path, 'chapters/') && ! ChapterImage::where('image_path', $path)->exists()) {
                $storage->delete($path);
            }
        }

        foreach ($chapterIds as $chapterId) {
            $directory = "chapters/{$chapterId}";
            if ($storage->directoryExists($directory) && $storage->allFiles($directory) === []) {
                $storage->deleteDirectory($directory);
            }
        }
    }
}
