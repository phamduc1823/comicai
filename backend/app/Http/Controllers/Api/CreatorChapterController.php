<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReorderChapterImagesRequest;
use App\Http\Requests\StoreCreatorChapterRequest;
use App\Http\Requests\UpdateCreatorChapterRequest;
use App\Http\Requests\UploadChapterImagesRequest;
use App\Http\Resources\ChapterImageResource;
use App\Http\Resources\CreatorChapterResource;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CreatorChapterController extends Controller
{
    use AuthorizesRequests;

    /**
     * Display a listing of chapters for a comic in Creator Studio.
     * - Creator: strictly allowed only for comics owned by the creator.
     * - Admin: authorized to view chapters across any comic.
     */
    public function indexForComic(Request $request, int|string $comicId): AnonymousResourceCollection
    {
        $comic = Comic::findOrFail($comicId);
        $this->authorize('viewAny', [Chapter::class, $comic]);

        $query = Chapter::query()
            ->where('comic_id', $comic->id)
            ->withCount('images')
            ->orderBy('chapter_number', 'desc')
            ->orderBy('id', 'desc');

        if ($request->filled('status')) {
            $statusVal = $request->input('status');
            if ($statusVal === 'reviewable') {
                $query->whereIn('status', ['draft', 'rejected']);
            } else {
                $query->where('status', $statusVal);
            }
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $chapters = $query->paginate($perPage);

        return CreatorChapterResource::collection($chapters);
    }

    /**
     * Get the next auto-assigned chapter number and any gap/missing numbers.
     */
    public function nextChapterNumber(int|string $comicId): JsonResponse
    {
        $comic = Comic::findOrFail($comicId);
        $this->authorize('viewAny', [Chapter::class, $comic]);

        $existingNumbers = Chapter::query()
            ->where('comic_id', $comic->id)
            ->orderBy('chapter_number', 'asc')
            ->pluck('chapter_number')
            ->map(fn ($n) => (int) $n)
            ->unique()
            ->values();

        $maxNum = $existingNumbers->max() ?? 0;
        $nextNum = $maxNum + 1;

        $missingNumbers = [];
        for ($i = 1; $i < $maxNum; $i++) {
            if (! $existingNumbers->contains($i)) {
                $missingNumbers[] = $i;
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'comic_id' => $comic->id,
                'next_chapter_number' => $nextNum,
                'missing_chapter_numbers' => $missingNumbers,
                'existing_chapter_numbers' => $existingNumbers->all(),
            ],
        ]);
    }

    /**
     * Store a newly created chapter in draft state for a comic with atomic integer numbering.
     */
    public function store(StoreCreatorChapterRequest $request, int|string $comicId): JsonResponse
    {
        $comic = Comic::findOrFail($comicId);
        $this->authorize('create', [Chapter::class, $comic]);

        $validated = $request->validated();
        $title = $validated['title'] ?? null;
        $isVip = (bool) ($validated['is_vip'] ?? false);
        $price = $isVip ? (int) ($validated['price'] ?? config('vip.default_price', 10)) : 0;

        $chapter = DB::transaction(function () use ($comic, $validated, $title, $isVip, $price) {
            // Lock comic row to prevent race conditions during concurrent chapter creation
            $lockedComic = Comic::where('id', $comic->id)->lockForUpdate()->firstOrFail();

            $existingNumbers = Chapter::query()
                ->where('comic_id', $lockedComic->id)
                ->lockForUpdate()
                ->pluck('chapter_number')
                ->map(fn ($n) => (int) $n)
                ->unique()
                ->values();

            $maxNum = $existingNumbers->max() ?? 0;
            $nextNum = $maxNum + 1;

            $missingNumbers = [];
            for ($i = 1; $i < $maxNum; $i++) {
                if (! $existingNumbers->contains($i)) {
                    $missingNumbers[] = $i;
                }
            }

            // Determine final integer chapter number
            if (isset($validated['chapter_number']) && $validated['chapter_number'] !== '' && $validated['chapter_number'] !== null) {
                $rawInput = (int) $validated['chapter_number'];
                if ($rawInput <= 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'chapter_number' => ['Số chương phải là số nguyên dương lớn hơn 0.'],
                    ]);
                }

                if ($existingNumbers->contains($rawInput)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'chapter_number' => ["Số thứ tự chương {$rawInput} đã tồn tại trong bộ truyện này."],
                    ]);
                }

                // If user chose an available missing gap, accept it; otherwise default to next sequential
                if (in_array($rawInput, $missingNumbers, true)) {
                    $finalNumber = $rawInput;
                } else {
                    $finalNumber = $nextNum;
                }
            } else {
                $finalNumber = $nextNum;
            }

            $canonicalNumber = (string) $finalNumber;
            $titlePart = ! empty($title) ? '-' . Str::slug($title) : '';
            $slug = Str::limit('chuong-' . $finalNumber . $titlePart, 175, '');

            $newChapter = new Chapter();
            $newChapter->comic_id = $lockedComic->id;
            $newChapter->chapter_number = $canonicalNumber;
            $newChapter->title = $title;
            $newChapter->slug = $slug;
            $newChapter->status = 'draft';
            $newChapter->rejection_reason = null;
            $newChapter->views_count = 0;
            $newChapter->is_vip = $isVip;
            $newChapter->price = $price;
            $newChapter->save();

            return $newChapter;
        });

        $chapter->load(['comic:id,title,slug,user_id', 'images']);

        return response()->json([
            'status' => 'success',
            'message' => 'Tạo chương mới thành công.',
            'data' => new CreatorChapterResource($chapter),
        ], 201);
    }

    /**
     * Display the specified chapter details with images ordered by page_number.
     */
    public function show(int|string $id): JsonResponse
    {
        $chapter = Chapter::with([
            'comic:id,title,slug,user_id',
            'images' => function ($q) {
                $q->orderBy('page_number', 'asc')->orderBy('id', 'asc');
            },
        ])->findOrFail($id);

        $this->authorize('view', $chapter);

        return response()->json([
            'status' => 'success',
            'data' => new CreatorChapterResource($chapter),
        ]);
    }

    /**
     * Update chapter details (chapter_number, title).
     * Prohibited when chapter is pending review or already published.
     */
    public function update(UpdateCreatorChapterRequest $request, int|string $id): JsonResponse
    {
        $chapter = Chapter::with('comic:id,title,slug,user_id')->findOrFail($id);
        $this->authorize('update', $chapter);

        $user = $request->user();

        if ($chapter->status === 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Không thể chỉnh sửa chương khi đang trong quá trình chờ duyệt.',
            ], 403);
        }

        if ($user->role !== 'admin' && $chapter->status === 'published') {
            return response()->json([
                'status' => 'error',
                'message' => 'Không thể chỉnh sửa chương đã xuất bản. Vui lòng thu hồi chương về bản nháp trước khi chỉnh sửa.',
            ], 403);
        }

        $validated = $request->validated();
        $statusError = null;

        DB::transaction(function () use ($id, $validated, $user, &$chapter, &$statusError) {
            $locked = Chapter::where('id', $id)->lockForUpdate()->firstOrFail();

            // Re-verify status on the locked model to prevent race conditions
            if ($locked->status === 'pending') {
                $statusError = [
                    'status' => 403,
                    'message' => 'Không thể chỉnh sửa chương khi đang trong quá trình chờ duyệt.',
                ];
                return;
            }

            if ($user->role !== 'admin' && $locked->status === 'published') {
                $statusError = [
                    'status' => 403,
                    'message' => 'Không thể chỉnh sửa chương đã xuất bản. Vui lòng thu hồi chương về bản nháp trước khi chỉnh sửa.',
                ];
                return;
            }

            if (isset($validated['chapter_number'])) {
                $rawNum = (int) $validated['chapter_number'];
                $canonicalNumber = (string) $rawNum;
                $locked->chapter_number = $canonicalNumber;
            } else {
                $canonicalNumber = (string) (int) (float) $locked->chapter_number;
            }

            if (array_key_exists('title', $validated)) {
                $locked->title = $validated['title'];
            }

            if (array_key_exists('is_vip', $validated)) {
                $locked->is_vip = (bool) $validated['is_vip'];
            }

            if (array_key_exists('price', $validated)) {
                $locked->price = $locked->is_vip ? (int) $validated['price'] : 0;
            } elseif ($locked->is_vip && (int) $locked->price === 0) {
                $locked->price = (int) config('vip.default_price', 10);
            } elseif (! $locked->is_vip) {
                $locked->price = 0;
            }

            $numClean = $canonicalNumber;
            $titlePart = ! empty($locked->title) ? '-' . Str::slug($locked->title) : '';
            $locked->slug = Str::limit('chuong-' . $numClean . $titlePart, 175, '');

            $locked->save();
            $chapter = $locked;
        });

        if ($statusError !== null) {
            return response()->json([
                'status' => 'error',
                'message' => $statusError['message'],
            ], $statusError['status']);
        }

        $chapter->load(['comic:id,title,slug,user_id', 'images']);

        return response()->json([
            'status' => 'success',
            'message' => 'Cập nhật chương thành công.',
            'data' => new CreatorChapterResource($chapter),
        ]);
    }

    /**
     * Upload one or multiple page images for the chapter.
     */
    public function uploadImages(UploadChapterImagesRequest $request, int|string $id): JsonResponse
    {
        $chapter = Chapter::with('comic:id,title,slug,user_id')->findOrFail($id);
        $this->authorize('manageImages', $chapter);

        $files = [];
        if ($request->hasFile('images')) {
            $files = $request->file('images');
            if (! is_array($files)) {
                $files = [$files];
            }
        } elseif ($request->hasFile('image')) {
            $files = [$request->file('image')];
        }

        if (empty($files)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Không có tệp ảnh nào được tải lên.',
            ], 422);
        }

        $newPaths = [];
        $createdImages = [];

        try {
            app(ChapterLockService::class)->withLockedChapter($chapter->id, function (Chapter $lockedChapter) use ($files, &$newPaths, &$createdImages): void {
                $this->authorize('manageImages', $lockedChapter);

                $currentMax = ChapterImage::where('chapter_id', $lockedChapter->id)
                    ->lockForUpdate()
                    ->max('page_number') ?? 0;

                foreach ($files as $file) {
                    $extension = $file->guessExtension() ?: 'webp';
                    $filename = Str::random(40) . '.' . $extension;
                    $path = $file->storeAs('chapters/' . $lockedChapter->id, $filename, 'public');
                    $newPaths[] = $path;

                    $width = null;
                    $height = null;
                    $realPath = $file->getRealPath();
                    if ($realPath && file_exists($realPath)) {
                        $imageSize = @getimagesize($realPath);
                        if ($imageSize) {
                            $width = $imageSize[0] ?? null;
                            $height = $imageSize[1] ?? null;
                        }
                    }

                    $currentMax++;
                    $image = new ChapterImage();
                    $image->chapter_id = $lockedChapter->id;
                    $image->page_number = $currentMax;
                    $image->image_path = $path;
                    $image->width = $width;
                    $image->height = $height;
                    $image->save();

                    $createdImages[] = $image;
                }

                $lockedChapter->touch();
            });
        } catch (\Throwable $e) {
            foreach ($newPaths as $path) {
                Storage::disk('public')->delete($path);
            }
            throw $e;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Tải lên ảnh trang truyện thành công.',
            'data' => ChapterImageResource::collection($createdImages),
        ], 201);
    }

    /**
     * Reorder page images of the chapter.
     */
    public function reorderImages(ReorderChapterImagesRequest $request, int|string $id): JsonResponse
    {
        $chapter = Chapter::with('comic:id,title,slug,user_id')->findOrFail($id);
        $this->authorize('manageImages', $chapter);

        $orderedIds = [];
        if ($request->has('image_ids')) {
            $orderedIds = array_values($request->input('image_ids'));
        } elseif ($request->has('orders')) {
            $orders = $request->input('orders');
            usort($orders, fn ($a, $b) => ($a['page_number'] <=> $b['page_number']));
            $orderedIds = array_column($orders, 'id');
        }

        $validationError = null;

        // Atomically lock parent chapter and reorder using temporary large offset to prevent unique constraint collisions (uk_chapter_images_page)
        // Note: page_number is unsignedInteger, so negative numbers cause MySQL error 1264 Out of range.
        app(ChapterLockService::class)->withLockedChapter($chapter->id, function (Chapter $lockedChapter) use ($orderedIds, &$validationError): void {
            $this->authorize('manageImages', $lockedChapter);

            $existingImages = ChapterImage::where('chapter_id', $lockedChapter->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($existingImages->isEmpty()) {
                $validationError = 'Chương chưa có ảnh nào để sắp xếp.';

                return;
            }

            foreach ($orderedIds as $imgId) {
                if (! $existingImages->has($imgId)) {
                    $validationError = 'Danh sách chứa ảnh không thuộc về chương này.';

                    return;
                }
            }

            if (count(array_unique($orderedIds)) !== $existingImages->count()) {
                $validationError = 'Danh sách sắp xếp phải chứa đúng và đủ tất cả các ảnh hiện có của chương.';

                return;
            }

            $tempOffset = 100000;

            foreach ($orderedIds as $index => $imgId) {
                ChapterImage::where('id', $imgId)->update(['page_number' => $tempOffset + $index + 1]);
            }

            foreach ($orderedIds as $index => $imgId) {
                ChapterImage::where('id', $imgId)->update(['page_number' => $index + 1]);
            }

            $lockedChapter->touch();
        });

        if ($validationError !== null) {
            return response()->json([
                'status' => 'error',
                'message' => $validationError,
            ], 422);
        }

        $images = ChapterImage::where('chapter_id', $chapter->id)->orderBy('page_number', 'asc')->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Sắp xếp lại thứ tự ảnh thành công.',
            'data' => ChapterImageResource::collection($images),
        ]);
    }

    /**
     * Delete a single page image from the chapter.
     */
    public function deleteImage(int|string $id, int|string $imageId): JsonResponse
    {
        $chapter = Chapter::with('comic:id,title,slug,user_id')->findOrFail($id);
        $this->authorize('manageImages', $chapter);

        $notFound = false;

        app(ChapterLockService::class)->withLockedChapter($chapter->id, function (Chapter $lockedChapter) use ($imageId, &$notFound): void {
            $this->authorize('manageImages', $lockedChapter);

            $image = ChapterImage::where('chapter_id', $lockedChapter->id)
                ->where('id', $imageId)
                ->lockForUpdate()
                ->first();

            if (! $image) {
                $notFound = true;

                return;
            }

            $pathToDelete = $image->image_path;
            $image->delete();

            // Re-index remaining images sequentially to avoid gaps and avoid unique collisions
            $remaining = ChapterImage::where('chapter_id', $lockedChapter->id)
                ->orderBy('page_number', 'asc')
                ->lockForUpdate()
                ->get();
            $tempOffset = 100000;
            foreach ($remaining as $idx => $img) {
                $img->page_number = $tempOffset + $idx + 1;
                $img->save();
            }
            foreach ($remaining as $idx => $img) {
                $img->page_number = $idx + 1;
                $img->save();
            }

            $lockedChapter->touch();
            DB::afterCommit(static function () use ($pathToDelete): void {
                if ($pathToDelete && str_starts_with($pathToDelete, 'chapters/')) {
                    Storage::disk('public')->delete($pathToDelete);
                }
            });
        });

        if ($notFound) {
            return response()->json([
                'status' => 'error',
                'message' => 'Ảnh không tồn tại hoặc không thuộc chương này.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Xóa ảnh trang truyện thành công.',
        ]);
    }

    /**
     * Submit chapter for admin review.
     * Allowed only when in draft or rejected status, and must contain at least 1 image.
     */
    public function submitReview(Request $request, int|string $id, NotificationService $notificationService): JsonResponse
    {
        $chapter = Chapter::with(['comic:id,title,slug,user_id', 'images'])->findOrFail($id);
        $this->authorize('submitReview', $chapter);

        $imagesCount = ChapterImage::where('chapter_id', $chapter->id)->count();
        if ($imagesCount === 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Chương truyện phải có ít nhất một ảnh trước khi gửi duyệt.',
            ], 422);
        }

        $isResubmission = $chapter->status === 'rejected' || ! empty($chapter->rejection_reason);
        DB::transaction(function () use ($id, &$chapter) {
            $locked = Chapter::with('comic:id,title,slug,user_id')
                ->where('id', $id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorize('submitReview', $locked);

            if (! in_array($locked->status, ['draft', 'rejected'], true)) {
                throw new \DomainException('Chỉ có thể gửi duyệt chương ở trạng thái bản nháp hoặc bị từ chối.');
            }

            $lockedImages = $locked->images()->orderBy('page_number')->orderBy('id')->get();
            if ($lockedImages->isEmpty()) {
                throw new \DomainException('Chương truyện phải có ít nhất một ảnh trước khi gửi duyệt.');
            }

            $locked->status = 'pending';
            $locked->rejection_reason = null;
            $locked->save();
            $chapter = $locked;
        });

        $chapter->load(['comic:id,title,slug,user_id', 'images']);

        // Dispatch real-time notification to all active administrators
        $creator = $request->user();
        if ($creator && $chapter->comic) {
            $batchKey = (string) Str::uuid();
            try {
                $notificationService->notifyChapterSubmittedForReview(
                    $chapter->comic,
                    $chapter,
                    $creator,
                    $isResubmission,
                    $batchKey
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Gửi duyệt chương thành công.',
            'data' => new CreatorChapterResource($chapter),
        ]);
    }

    /**
     * Bulk submit review for multiple draft/rejected chapters of a comic.
     */
    public function bulkSubmitReview(
        Request $request,
        int|string $comicId,
        NotificationService $notificationService,
        ChapterLockService $lockService,
    ): JsonResponse {
        $comic = Comic::findOrFail($comicId);
        $this->authorize('bulkSubmitReview', [Chapter::class, $comic]);

        $validated = $request->validate([
            'chapter_ids' => ['required', 'array', 'min:1'],
            'chapter_ids.*' => ['integer', 'distinct'],
        ], [
            'chapter_ids.required' => 'Vui lòng chọn ít nhất một chương để gửi duyệt.',
            'chapter_ids.min' => 'Vui lòng chọn ít nhất một chương để gửi duyệt.',
            'chapter_ids.*.integer' => 'Mã chương không hợp lệ.',
        ]);

        $selectedChapterIds = array_values(array_unique(array_map('intval', $validated['chapter_ids'])));
        $validationError = null;
        $hasRejected = false;
        $submittedIds = [];

        $lockService->withLockedChapters(
            $selectedChapterIds,
            function ($lockedChapters, array $sortedIds) use (
                $comic,
                &$validationError,
                &$hasRejected,
                &$submittedIds
            ): void {
                if ($lockedChapters->count() !== count($sortedIds)) {
                    $validationError = 'Một hoặc nhiều chương được chọn không tồn tại.';

                    return;
                }

                foreach ($lockedChapters as $chapter) {
                    if ((int) $chapter->comic_id !== (int) $comic->id) {
                        $validationError = 'Một hoặc nhiều chương không thuộc bộ truyện này.';

                        return;
                    }

                    $chapNum = rtrim(rtrim((string) $chapter->chapter_number, '0'), '.');
                    if (! in_array($chapter->status, ['draft', 'rejected'], true)) {
                        $validationError = "Chỉ có thể gửi duyệt các chương ở trạng thái bản nháp hoặc bị từ chối (Chương #{$chapNum} đang ở trạng thái '{$chapter->status}').";

                        return;
                    }

                    $imgs = $chapter->images()->orderBy('page_number')->orderBy('id')->get();
                    if ($imgs->isEmpty()) {
                        $validationError = "Chương #{$chapNum} phải có ít nhất một ảnh trước khi gửi duyệt.";

                        return;
                    }

                    if ($chapter->status === 'rejected' || ! empty($chapter->rejection_reason)) {
                        $hasRejected = true;
                    }
                }

                foreach ($lockedChapters as $locked) {
                    $locked->status = 'pending';
                    $locked->rejection_reason = null;
                    $locked->save();

                    $cid = (int) $locked->id;
                    $submittedIds[] = $cid;
                }
            }
        );

        if ($validationError !== null) {
            return response()->json([
                'status' => 'error',
                'message' => $validationError,
            ], 422);
        }

        $submittedCount = count($submittedIds);
        $creator = $request->user();
        if ($creator) {
            $batchKey = (string) Str::uuid();
            try {
                $notificationService->notifyChaptersBulkSubmittedForReview(
                    $comic,
                    $creator,
                    $submittedCount,
                    $batchKey,
                    $hasRejected
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "Đã gửi duyệt {$submittedCount} chương thành công.",
            'data' => [
                'submitted_count' => $submittedCount,
                'chapter_ids' => $submittedIds,
            ],
        ]);
    }

    /**
     * Cancel/withdraw review request, moving chapter from pending back to draft.
     */
    public function cancelReview(int|string $id, ChapterLockService $lockService): JsonResponse
    {
        $chapter = Chapter::with(['comic:id,title,slug,user_id', 'images'])->findOrFail($id);
        $this->authorize('cancelReview', $chapter);

        $lockService->withLockedChapter($id, function (Chapter $locked) use (&$chapter): void {
            $this->authorize('cancelReview', $locked);

            if ($locked->status !== 'pending') {
                throw new \DomainException('Chỉ có thể rút yêu cầu duyệt khi chương đang chờ duyệt.');
            }

            $locked->status = 'draft';
            $locked->save();
            $chapter = $locked;
        });

        $chapter->load(['comic:id,title,slug,user_id', 'images']);

        // Dismiss pending admin review notifications
        app(\App\Services\NotificationService::class)->dismissPendingReviewsForChapter($chapter);

        return response()->json([
            'status' => 'success',
            'message' => 'Rút yêu cầu duyệt chương thành công.',
            'data' => new CreatorChapterResource($chapter),
        ]);
    }

    /**
     * Recall a published chapter back to draft.
     */
    public function recall(int|string $id, ChapterLockService $lockService): JsonResponse
    {
        $chapter = Chapter::with(['comic:id,title,slug,user_id', 'images'])->findOrFail($id);
        $this->authorize('recall', $chapter);

        $lockService->withLockedChapter($id, function (Chapter $locked) use (&$chapter): void {
            $this->authorize('recall', $locked);

            if ($locked->status !== 'published') {
                throw new \DomainException('Chỉ có thể thu hồi chương đã phát hành.');
            }

            // Tác giả còn công nợ phải giữ chương đã đăng để doanh thu tiếp tục trừ nợ; quản trị viên không bị chặn.
            $user = request()->user();
            if ($user->role !== 'admin' && (int) $user->wallet()->value('debt_balance') > 0) {
                abort(422, 'Bạn đang có công nợ chưa trừ hết nên chưa thể thu hồi chương đã đăng. Vui lòng liên hệ quản trị viên nếu cần sửa chương.');
            }

            $locked->status = 'draft';
            $locked->save();
            $chapter = $locked;
        });

        $chapter->load(['comic:id,title,slug,user_id', 'images']);

        // Dismiss pending admin review notifications
        app(\App\Services\NotificationService::class)->dismissPendingReviewsForChapter($chapter);

        return response()->json([
            'status' => 'success',
            'message' => 'Thu hồi chương về bản nháp thành công.',
            'data' => new CreatorChapterResource($chapter),
        ]);
    }
}
