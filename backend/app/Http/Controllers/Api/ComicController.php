<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListComicsRequest;
use App\Http\Resources\ComicDetailResource;
use App\Http\Resources\ComicListResource;
use App\Models\Comic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ComicController extends Controller
{
    /**
     * Display a paginated listing of approved comics with filters and sorting.
     */
    public function index(ListComicsRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);

        $query = Comic::query()
            ->select([
                'id',
                'title',
                'slug',
                'alternative_titles',
                'author_name',
                'user_id',
                'cover_path',
                'age_rating',
                'status',
                'is_vip',
                'price',
                'views_count',
                'follows_count',
                'is_featured',
                'approval_status',
                'created_at',
                'updated_at',
            ])
            ->where('approval_status', 'approved')
            ->withCount([
                'chapters as published_chapters_count' => function ($q) {
                    $q->where('status', 'published');
                },
                'ratings as ratings_count',
            ])
            ->withAvg('ratings as rating_average', 'rating')
            ->with([
                'genres:id,name,slug,description',
                'tags:id,name,slug,description',
                'user:id,name,avatar_path',
                'latestPublishedChapter:id,comic_id,chapter_number,title,slug,created_at,updated_at',
            ]);

        // Helper to extract list from singular or plural parameter (string or array)
        $extractList = function (array $validated, string $singular, string $plural): array {
            $raw = $validated[$plural] ?? $validated[$singular] ?? [];
            if (is_string($raw)) {
                $raw = str_contains($raw, ',') ? explode(',', $raw) : [$raw];
            }
            if (! is_array($raw)) {
                return [];
            }
            return array_values(array_unique(array_filter(array_map('trim', $raw), fn ($v) => $v !== '')));
        };

        // Filter by genre slug (OR within group)
        $genres = $extractList($validated, 'genre', 'genres');
        if (! empty($genres)) {
            $query->whereHas('genres', function ($q) use ($genres) {
                $q->whereIn('slug', $genres);
            });
        }

        // Filter by tag slug (OR within group)
        $tags = $extractList($validated, 'tag', 'tags');
        if (! empty($tags)) {
            $query->whereHas('tags', function ($q) use ($tags) {
                $q->whereIn('slug', $tags);
            });
        }

        // Filter by comic status (OR within group: ongoing, completed, hiatus)
        $statuses = $extractList($validated, 'status', 'statuses');
        if (! empty($statuses)) {
            $query->whereIn('status', $statuses);
        }

        // Filter by featured status
        if (isset($validated['is_featured'])) {
            $query->where('is_featured', filter_var($validated['is_featured'], FILTER_VALIDATE_BOOLEAN));
        } elseif (isset($validated['featured'])) {
            $query->where('is_featured', filter_var($validated['featured'], FILTER_VALIDATE_BOOLEAN));
        }

        // Filter by VIP status
        if (isset($validated['is_vip'])) {
            $isVip = filter_var($validated['is_vip'], FILTER_VALIDATE_BOOLEAN);
            $query->where('is_vip', $isVip);
            if ($isVip) {
                $query->whereNotNull('price')->where('price', '>', 0);
            }
        } elseif (isset($validated['vip'])) {
            $isVip = filter_var($validated['vip'], FILTER_VALIDATE_BOOLEAN);
            $query->where('is_vip', $isVip);
            if ($isVip) {
                $query->whereNotNull('price')->where('price', '>', 0);
            }
        }

        // Keyword search with safe % and _ wildcard escaping
        if (! empty($validated['q'])) {
            $escaped = addcslashes($validated['q'], '%_\\');
            $searchTerm = "%{$escaped}%";

            $query->where(function ($q) use ($searchTerm) {
                $q->whereRaw('title LIKE ? ESCAPE ?', [$searchTerm, '\\'])
                  ->orWhereRaw('author_name LIKE ? ESCAPE ?', [$searchTerm, '\\'])
                  ->orWhereRaw('alternative_titles LIKE ? ESCAPE ?', [$searchTerm, '\\']);
            });
        }

        // Sorting with multi-criteria priority and deterministic id tie-break
        $sorts = $extractList($validated, 'sort', 'sorts');
        if (empty($sorts)) {
            $sorts = ['latest'];
        }

        foreach ($sorts as $sort) {
            match ($sort) {
                'views', 'weekly_views' => $query->orderBy('views_count', 'desc'),
                'follows' => $query->orderBy('follows_count', 'desc'),
                'updated' => $query->orderByDesc(
                    \App\Models\Chapter::select('created_at')
                        ->whereColumn('chapters.comic_id', 'comics.id')
                        ->where('status', 'published')
                        ->latest()
                        ->limit(1)
                )->orderBy('updated_at', 'desc'),
                'latest' => $query->orderBy('created_at', 'desc'),
                default => null,
            };
        }
        $query->orderBy('id', 'desc');

        $comics = $query->paginate($perPage);

        return ComicListResource::collection($comics);
    }

    /**
     * Display the specified approved comic by slug.
     */
    public function show(Request $request, string $slug): JsonResponse|ComicDetailResource
    {
        $currentUser = $request->user() ?? $request->user('sanctum');

        $query = Comic::query()
            ->where(function ($q) use ($slug) {
                if (is_numeric($slug)) {
                    $q->where('id', (int) $slug)->orWhere('slug', $slug);
                } else {
                    $q->where('slug', $slug);
                }
            })
            ->withCount([
                'chapters as published_chapters_count' => function ($q) {
                    $q->where('status', 'published');
                },
                'ratings as ratings_count',
            ])
            ->withAvg('ratings as rating_average', 'rating')
            ->with([
                'genres:id,name,slug,description',
                'tags:id,name,slug,description',
                'user:id,name,avatar_path',
                'chapters' => function ($q) {
                    $q->where('status', 'published')
                      ->orderBy('chapter_number', 'asc')
                      ->orderBy('id', 'asc');
                },
            ]);

        if (! $currentUser || $currentUser->role !== 'admin') {
            $query->where(function ($q) use ($currentUser) {
                $q->where('approval_status', 'approved');
                if ($currentUser) {
                    $q->orWhere('user_id', $currentUser->id);
                }
            });
        }

        if ($currentUser) {
            $query->withExists([
                'follows as is_followed' => function ($q) use ($currentUser) {
                    $q->where('user_id', $currentUser->id);
                },
                'bookmarks as is_bookmarked' => function ($q) use ($currentUser) {
                    $q->where('user_id', $currentUser->id);
                },
            ]);
        }

        $comic = $query->first();

        if (! $comic) {
            return response()->json([
                'status' => 'error',
                'message' => 'Truyện không tồn tại hoặc chưa được phát hành công khai.',
            ], 404);
        }

        // Truyện miễn phí thì không chương nào hiện khoá VIP (chỉ đổi dữ liệu trả về, không lưu)
        if (! $comic->is_vip) {
            $comic->chapters->each(fn ($chapter) => $chapter->forceFill(['is_vip' => false, 'price' => 0]));
        }

        if ($currentUser) {
            $comic->user_rating = \App\Models\ComicRating::where('comic_id', $comic->id)
                ->where('user_id', $currentUser->id)
                ->value('rating');
        }

        return new ComicDetailResource($comic);
    }
}
