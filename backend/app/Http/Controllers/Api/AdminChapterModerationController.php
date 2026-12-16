<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RejectChapterRequest;
use App\Http\Resources\AdminModerationChapterResource;
use App\Models\Chapter;
use App\Models\Comic;
use App\Services\ChapterLockService;
use App\Services\NotificationService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminChapterModerationController extends Controller
{
    use AuthorizesRequests;

    /**
     * Display a paginated listing of chapters in the moderation queue (status=pending).
     * Supports:
     * - comic_id: filter chapters for a specific comic
     * - per_page: 1 to 50 (default 15)
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Chapter::where('status', 'pending');

        if ($request->filled('comic_id')) {
            $query->where('comic_id', $request->integer('comic_id'));
        }

        $query->with([
            'comic:id,title,slug,user_id,approval_status,status',
            'comic.user:id,name,avatar_path',
            'images' => function ($q) {
                $q->orderBy('page_number', 'asc')->orderBy('id', 'asc');
            },
            'approver:id,name',
        ]);

        // Stable sorting: newest submission first, secondary sort by ID DESC
        $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');

        $perPage = min(max($request->integer('per_page', 15), 1), 50);
        $chapters = $query->paginate($perPage);

        return AdminModerationChapterResource::collection($chapters);
    }

    /**
     * Approve and publish a pending chapter.
     * Prerequisite: Parent comic must be approved.
     */
    public function approve(
        Request $request,
        int|string $id,
        NotificationService $notificationService,
        ChapterLockService $lockService,
    ): JsonResponse {
        $chapter = Chapter::with('comic')->findOrFail($id);

        if ($chapter->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Chỉ có thể duyệt chương truyện đang trong trạng thái chờ duyệt.',
            ], 422);
        }

        $this->authorize('approve', $chapter);

        $statusError = null;
        $updatedChapter = null;
        $lockService->withLockedChapter(
            $id,
            function (Chapter $lockedChapter) use ($request, &$statusError, &$updatedChapter): void {
                $lockedComic = $lockedChapter->comic;
                if (! $lockedComic || $lockedComic->approval_status !== 'approved') {
                    $statusLabel = $lockedComic ? $lockedComic->approval_status : 'unknown';
                    $statusError = [
                        'status' => 422,
                        'message' => 'Không thể duyệt xuất bản chương khi bộ truyện chưa được duyệt (trạng thái hiện tại: ' . $statusLabel . ').',
                    ];

                    return;
                }

                if ($lockedChapter->status !== 'pending') {
                    $statusError = [
                        'status' => 422,
                        'message' => 'Chỉ có thể duyệt chương truyện đang trong trạng thái chờ duyệt.',
                    ];

                    return;
                }

                $lockedChapter->status = 'published';
                $lockedChapter->rejection_reason = null;
                $lockedChapter->approved_by = $request->user()->id;
                $lockedChapter->approved_at = now();
                $lockedChapter->save();

                $updatedChapter = $lockedChapter;
            },
            lockParentComic: true
        );

        if ($statusError !== null) {
            return response()->json([
                'status' => 'error',
                'message' => $statusError['message'],
            ], $statusError['status']);
        }

        $updatedChapter->load([
            'comic:id,title,slug,user_id,approval_status,status',
            'comic.user:id,name,avatar_path',
            'images',
            'approver:id,name',
        ]);

        if ($request->user() && $updatedChapter->comic) {
            $notificationService->notifyChaptersBatchReviewed(
                comic: $updatedChapter->comic,
                admin: $request->user(),
                approvedCount: 1,
                rejectedCount: 0
            );

            // Notify followers about new chapter published
            $notificationService->notifyFollowersNewChapter($updatedChapter->comic, $updatedChapter);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Duyệt xuất bản chương truyện thành công.',
            'data' => new AdminModerationChapterResource($updatedChapter),
        ]);
    }

    /**
     * Reject a pending chapter with reason.
     */
    public function reject(
        RejectChapterRequest $request,
        int|string $id,
        NotificationService $notificationService,
        ChapterLockService $lockService,
    ): JsonResponse {
        $chapter = Chapter::with('comic')->findOrFail($id);

        if ($chapter->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Chỉ có thể từ chối chương truyện đang trong trạng thái chờ duyệt.',
            ], 422);
        }

        $this->authorize('reject', $chapter);

        $validated = $request->validated();
        $statusError = null;
        $updatedChapter = null;

        $lockService->withLockedChapter(
            $id,
            function (Chapter $lockedChapter) use ($request, $validated, &$statusError, &$updatedChapter): void {
                if ($lockedChapter->status !== 'pending') {
                    $statusError = [
                        'status' => 422,
                        'message' => 'Chỉ có thể từ chối chương truyện đang trong trạng thái chờ duyệt.',
                    ];

                    return;
                }

                $lockedChapter->status = 'rejected';
                $lockedChapter->rejection_reason = $validated['rejection_reason'];
                $lockedChapter->approved_by = $request->user()->id;
                $lockedChapter->approved_at = now();
                $lockedChapter->save();

                $updatedChapter = $lockedChapter;
            }
        );

        if ($statusError !== null) {
            return response()->json([
                'status' => 'error',
                'message' => $statusError['message'],
            ], $statusError['status']);
        }

        $updatedChapter->load([
            'comic:id,title,slug,user_id,approval_status,status',
            'comic.user:id,name,avatar_path',
            'images',
            'approver:id,name',
        ]);

        if ($request->user() && $updatedChapter->comic) {
            $notificationService->notifyChaptersBatchReviewed(
                comic: $updatedChapter->comic,
                admin: $request->user(),
                approvedCount: 0,
                rejectedCount: 1,
                reason: $validated['rejection_reason']
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Từ chối duyệt chương truyện thành công.',
            'data' => new AdminModerationChapterResource($updatedChapter),
        ]);
    }
}
