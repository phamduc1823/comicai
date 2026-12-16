<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ChapterReaderResource;
use App\Http\Resources\ChapterSummaryResource;
use App\Models\Chapter;
use App\Models\Comic;
use App\Services\Contracts\ChapterUnlockServiceInterface;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ChapterController extends Controller
{
    /**
     * Display a listing of published chapters for the specified approved comic.
     */
    public function index(Request $request, string $slug): JsonResponse|AnonymousResourceCollection
    {
        $currentUser = $request->user() ?? $request->user('sanctum');

        $query = Comic::query()
            ->select(['id', 'title', 'slug', 'user_id', 'approval_status', 'is_vip'])
            ->where(function ($q) use ($slug) {
                if (is_numeric($slug)) {
                    $q->where('id', (int) $slug)->orWhere('slug', $slug);
                } else {
                    $q->where('slug', $slug);
                }
            });

        if (! $currentUser || $currentUser->role !== 'admin') {
            $query->where(function ($q) use ($currentUser) {
                $q->where('approval_status', 'approved');
                if ($currentUser) {
                    $q->orWhere('user_id', $currentUser->id);
                }
            });
        }

        $comic = $query->first();

        if (! $comic) {
            return response()->json([
                'status' => 'error',
                'message' => 'Truyện không tồn tại hoặc chưa được phát hành công khai.',
            ], 404);
        }

        $chapters = Chapter::query()
            ->where('comic_id', $comic->id)
            ->where('status', 'published')
            ->orderBy('chapter_number', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        // Truyện miễn phí thì không chương nào hiện khoá VIP
        if (! $comic->is_vip) {
            $chapters->each(fn ($chapter) => $chapter->forceFill(['is_vip' => false, 'price' => 0]));
        }

        return ChapterSummaryResource::collection($chapters);
    }

    /**
     * Display the specified published chapter with reading pages and navigation.
     */
    public function show(Request $request, string $slug, string $chapterNumber): JsonResponse|ChapterReaderResource
    {
        // Validate chapter number format (accepts positive integer or legacy decimal during transition)
        if (! preg_match('/^[0-9]{1,6}(\.[0-9]{1,2})?$/', $chapterNumber)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Chương không tồn tại hoặc chưa được phát hành.',
            ], 404);
        }

        $intNumber = (int) (float) $chapterNumber;
        $canonicalNumber = sprintf('%.2f', (float) $chapterNumber);

        $currentUser = $request->user() ?? $request->user('sanctum');

        $comicQuery = Comic::query()
            ->select(['id', 'title', 'slug', 'user_id', 'approval_status', 'is_vip', 'price'])
            ->where(function ($q) use ($slug) {
                if (is_numeric($slug)) {
                    $q->where('id', (int) $slug)->orWhere('slug', $slug);
                } else {
                    $q->where('slug', $slug);
                }
            });

        if (! $currentUser || $currentUser->role !== 'admin') {
            $comicQuery->where(function ($q) use ($currentUser) {
                $q->where('approval_status', 'approved');
                if ($currentUser) {
                    $q->orWhere('user_id', $currentUser->id);
                }
            });
        }

        $comic = $comicQuery->first();

        if (! $comic) {
            return response()->json([
                'status' => 'error',
                'message' => 'Truyện không tồn tại hoặc chưa được phát hành công khai.',
            ], 404);
        }

        $chapter = Chapter::query()
            ->where('comic_id', $comic->id)
            ->where('status', 'published')
            ->where(function ($q) use ($intNumber, $canonicalNumber) {
                $q->where('chapter_number', $intNumber)
                  ->orWhere('chapter_number', $canonicalNumber);
            })
            ->with([
                'images' => function ($q) {
                    $q->orderBy('page_number', 'asc')->orderBy('id', 'asc');
                },
            ])
            ->first();

        // Fallback: If not found by chapter_number, check if $chapterNumber matches a published chapter ID
        if (! $chapter && is_numeric($chapterNumber)) {
            $chapter = Chapter::query()
                ->where('comic_id', $comic->id)
                ->where('status', 'published')
                ->where('id', (int) $chapterNumber)
                ->with([
                    'images' => function ($q) {
                        $q->orderBy('page_number', 'asc')->orderBy('id', 'asc');
                    },
                ])
                ->first();
        }

        if (! $chapter) {
            return response()->json([
                'status' => 'error',
                'message' => 'Chương không tồn tại hoặc chưa được phát hành.',
            ], 404);
        }

        // Avoid extra query for comic in resource
        $chapter->setRelation('comic', $comic);

        // Fetch adjacent published chapters for reader navigation using actual chapter number
        $actualNumber = (int) (float) $chapter->chapter_number;
        $prevChapter = Chapter::query()
            ->where('comic_id', $comic->id)
            ->where('status', 'published')
            ->where('chapter_number', '<', $actualNumber)
            ->orderBy('chapter_number', 'desc')
            ->orderBy('id', 'desc')
            ->first(['id', 'chapter_number', 'title', 'slug']);

        $nextChapter = Chapter::query()
            ->where('comic_id', $comic->id)
            ->where('status', 'published')
            ->where('chapter_number', '>', $actualNumber)
            ->orderBy('chapter_number', 'asc')
            ->orderBy('id', 'asc')
            ->first(['id', 'chapter_number', 'title', 'slug']);

        $navigation = [
            'prev_chapter' => $prevChapter ? [
                'id' => $prevChapter->id,
                'chapter_number' => (string) (int) (float) $prevChapter->chapter_number,
                'title' => $prevChapter->title,
                'slug' => $prevChapter->slug,
            ] : null,
            'next_chapter' => $nextChapter ? [
                'id' => $nextChapter->id,
                'chapter_number' => (string) (int) (float) $nextChapter->chapter_number,
                'title' => $nextChapter->title,
                'slug' => $nextChapter->slug,
            ] : null,
        ];

        // VIP access evaluation
        $isVip = (bool) $comic->is_vip;

        $vipContext = [
            'is_vip' => $isVip,
            'is_unlocked' => true,
            'comic_price' => (int) ($comic->price ?? 0),
        ];

        if ($isVip) {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? $request->user();
            $purchaseService = app(\App\Services\Contracts\ComicPurchaseServiceInterface::class);
            $canAccess = $purchaseService->canAccessChapter($user, $chapter);

            if ($canAccess) {
                $vipContext['is_unlocked'] = true;
                if ($user && ($user->role === 'admin' || $comic->user_id === $user->id)) {
                    $vipContext['bypass_reason'] = 'creator_or_admin';
                } elseif ($user && $purchaseService->hasPurchasedComic($user, $comic)) {
                    $vipContext['bypass_reason'] = 'comic_purchased';
                }
            } else {
                $vipContext['is_unlocked'] = false;
                $chapter->setRelation('images', collect([]));
                if ($user) {
                    $walletService = app(WalletServiceInterface::class);
                    $vipContext['user_balance'] = $walletService->getBalance($user);
                }
            }
        }

        // Increment view count when readable chapter is opened (with 30-min debounce per user/IP)
        if ($vipContext['is_unlocked']) {
            $userId = $request->user('sanctum')?->id ?? $request->user()?->id;
            $ip = $request->ip() ?: '127.0.0.1';
            $identifier = $userId ? "u_{$userId}" : 'ip_'.md5($ip);
            $viewKey = "viewed_chapter_{$chapter->id}_{$identifier}";

            if (\Illuminate\Support\Facades\Cache::add($viewKey, true, now()->addMinutes(30))) {
                Chapter::where('id', $chapter->id)->increment('views_count');
                Comic::where('id', $comic->id)->increment('views_count');
                $chapter->views_count++;
            }
        }

        return new ChapterReaderResource($chapter, $navigation, $vipContext);
    }
}
