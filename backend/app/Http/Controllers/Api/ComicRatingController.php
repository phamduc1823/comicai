<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreComicRatingRequest;
use App\Models\Comic;
use App\Models\ComicRating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ComicRatingController extends Controller
{
    /**
     * Submit or update user's rating (1 to 5 stars) for a comic.
     * POST /api/comics/{slug}/rating
     */
    public function store(StoreComicRatingRequest $request, string $slug): JsonResponse
    {
        $user = $request->user();

        $comic = Comic::where('approval_status', 'approved')
            ->where(function ($q) use ($slug) {
                if (is_numeric($slug)) {
                    $q->where('id', (int) $slug)->orWhere('slug', $slug);
                } else {
                    $q->where('slug', $slug);
                }
            })
            ->first();

        if (! $comic) {
            return response()->json([
                'status' => 'error',
                'message' => 'Truyện không tồn tại hoặc chưa được phát hành công khai.',
            ], 404);
        }

        $validated = $request->validated();
        $ratingValue = (int) $validated['rating'];

        // Enforce 1 rating per user per comic; update old rating if exists
        $rating = ComicRating::updateOrCreate(
            [
                'comic_id' => $comic->id,
                'user_id' => $user->id,
            ],
            [
                'rating' => $ratingValue,
            ]
        );

        // Compute actual average and count from database records
        $avg = $comic->ratings()->avg('rating');
        $count = $comic->ratings()->count();

        $formattedAvg = $avg !== null ? (float) number_format((float) $avg, 1, '.', '') : null;

        return response()->json([
            'status' => 'success',
            'message' => 'Đánh giá của bạn đã được ghi nhận thành công.',
            'data' => [
                'comic_id' => $comic->id,
                'rating_average' => $formattedAvg,
                'ratings_count' => $count,
                'user_rating' => $rating->rating,
            ],
        ]);
    }

    /**
     * Get rating summary and current user rating for a comic.
     * GET /api/comics/{slug}/rating
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $user = $request->user() ?? $request->user('sanctum');

        $comic = Comic::where('approval_status', 'approved')
            ->where(function ($q) use ($slug) {
                if (is_numeric($slug)) {
                    $q->where('id', (int) $slug)->orWhere('slug', $slug);
                } else {
                    $q->where('slug', $slug);
                }
            })
            ->first();

        if (! $comic) {
            return response()->json([
                'status' => 'error',
                'message' => 'Truyện không tồn tại hoặc chưa được phát hành công khai.',
            ], 404);
        }

        $avg = $comic->ratings()->avg('rating');
        $count = $comic->ratings()->count();
        $userRating = $user ? $comic->ratings()->where('user_id', $user->id)->value('rating') : null;

        $formattedAvg = $avg !== null ? (float) number_format((float) $avg, 1, '.', '') : null;

        return response()->json([
            'status' => 'success',
            'data' => [
                'comic_id' => $comic->id,
                'rating_average' => $formattedAvg,
                'ratings_count' => $count,
                'user_rating' => $userRating ? (int) $userRating : null,
            ],
        ]);
    }
}
