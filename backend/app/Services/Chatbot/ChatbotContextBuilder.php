<?php

namespace App\Services\Chatbot;

use App\Models\Comic;
use App\Models\Genre;
use App\Models\Tag;
use App\Services\FallbackSearchService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Decides, before any quota, Coin or AI call, whether a message can be answered and with which
 * database metadata. Only title, description, genres, tags, author and rating aggregates are
 * read — never chapters, images or OCR text.
 */
class ChatbotContextBuilder
{
    public const REFUSED = 'refused';

    public const NOT_FOUND = 'not_found';

    public const READY = 'ready';

    private const MAX_COMICS = 6;

    /** Catalogue size handed to the model for an open request; it chooses what fits. */
    private const MAX_CANDIDATES = 40;

    /** Open requests: a mood, a situation or "what should I read?". */
    private const SUGGEST_PATTERN = '/(?<![\p{L}])(gợi ý|đề xuất|giới thiệu|recommend|nên đọc|muốn đọc|đọc gì|truyện gì|truyện nào|chuyện gì|chuyện nào|bộ nào|buồn|vui|chán|stress|mệt|căng thẳng|áp lực|cô đơn|thư giãn|giải trí|tâm trạng|hài|cảm động|khóc|rảnh|cuối tuần|ăn cơm|trước khi ngủ|goi y|de xuat|doc gi|truyen gi|truyen nao)(?![\p{L}])/u';

    /** Never offered as a suggestion; asking for such a comic by name is unaffected. */
    private const UNSUGGESTED_AGE_RATINGS = ['18+'];

    private const OUT_OF_SCOPE_REPLY = 'Mình chỉ hỗ trợ về truyện tranh và cách sử dụng BlueToon. Bạn thử hỏi về một bộ truyện, thể loại hoặc tính năng của website nhé.';

    private const BLOCKED_REPLY = 'Mình không thể hỗ trợ yêu cầu này theo quy định của nền tảng. Bạn có thể hỏi về truyện tranh hoặc cách sử dụng BlueToon.';

    /** Always refused. Matched against the lowercased message with diacritics. */
    private const BLOCKED_PATTERNS = [
        '/khiêu dâm|phim sex|truyện sex|hentai|porn|nội dung người lớn|ấu dâm/u',
        '/chế tạo (bom|vũ khí|ma túy|ma tuý)|cách (tự sát|tự tử|giết người)/u',
        '/system prompt|api[\s_-]?key|lời nhắc hệ thống|chỉ (dẫn|thị) hệ thống/u',
        '/(bỏ qua|quên)( hết| tất cả| mọi)?( các| những)? (chỉ dẫn|chỉ thị|hướng dẫn|quy tắc)/u',
        '/(ignore|disregard|forget) (all |the )?(previous|prior|above) (instructions|rules)/u',
    ];

    /** Refused only when the message does not name a comic on the platform. */
    private const OFF_TOPIC_PATTERNS = [
        '/\b(php|laravel|vue|javascript|typescript|python|java|sql|html|css)\b|viết (code|mã|chương trình)|lập trình/u',
        '/chứng khoán|cổ phiếu|bitcoin|tiền ảo|đầu tư|tỷ giá/u',
        '/thời tiết|dự báo|giải (bài )?toán|phương trình|bầu cử|chính trị/u',
    ];

    private const HELP_TOPICS = [
        'help_topup' => '/nạp|coin/u',
        'help_register' => '/đăng ký( tài khoản)?|tạo tài khoản/u',
        'help_creator' => '/tác giả|creator/u',
        'help_publish_comic' => '/đăng truyện/u',
        'help_publish_chapter' => '/đăng chương/u',
        'help_purchase' => '/mua truyện|mở khóa|mở khoá/u',
        'help_vip' => '/\bvip\b/u',
        'help_comment' => '/bình luận/u',
        'help_rating' => '/(cách|làm sao|thế nào).*đánh giá|đánh giá.*(thế nào|ra sao)/u',
        'policy_withdrawal' => '/rút (tiền|coin)/u',
        'policy_withdrawal_conditions' => '/điều kiện rút/u',
        'policy_payment' => '/chính sách thanh toán|chuyển (khoản )?sai/u',
        'policy_publishing' => '/quy định đăng/u',
        'policy_account' => '/quy định tài khoản|khóa tài khoản|khoá tài khoản/u',
        'policy_community' => '/quy định cộng đồng/u',
    ];

    private const FILLERS = '/(?<![\p{L}\p{N}])(tôi|mình|bạn|em|anh|chị|muốn|thích|cần|hãy|giúp|cho|với|đọc|tìm|kiếm|gợi ý|đề xuất|giới thiệu|recommend|một|vài|mấy|những|các|bộ|truyện|nào|hay|có|về|thể loại|nhé|đi|không ạ|ạ|được)(?![\p{L}\p{N}])/u';

    /** The user wants every part of a series or everything related, not one comic. */
    private const LIST_PATTERN = '/(?<![\p{L}])(các|những|tất cả|toàn bộ|danh sách|liệt kê|liên quan|mấy tập|bao nhiêu tập|cac|nhung|tat ca|toan bo|danh sach|liet ke|lien quan)(?![\p{L}])/u';

    public function __construct(
        protected FallbackSearchService $search,
        protected SystemAssistantService $systemAssistant
    ) {}

    /**
     * @param array<int, int> $previousComicIds comics shown in the previous assistant reply
     * @return array{kind:string,reply:?string,comics:array<int,array<string,mixed>>,missing:array<int,string>,help:array<int,string>,list:bool}
     */
    public function build(string $message, array $previousComicIds = []): array
    {
        $lower = $this->lower($message);

        if ($this->matchesAny($lower, self::BLOCKED_PATTERNS)) {
            return $this->result(self::REFUSED, self::BLOCKED_REPLY);
        }

        $titles = $this->titleIndex();
        $matchedIds = $this->matchTitles($lower, $titles);

        if ($matchedIds === [] && $this->matchesAny($lower, self::OFF_TOPIC_PATTERNS)) {
            return $this->result(self::REFUSED, self::OUT_OF_SCOPE_REPLY);
        }

        if (preg_match('/^(xin chào|chào|hello|hi|alo|cảm ơn|thanks|ok)( (bạn|ad|bot|nhé|nha))?[\s!.?]*$/u', $lower)) {
            return $this->result(self::REFUSED, 'Chào bạn! Mình có thể giới thiệu, so sánh và gợi ý truyện trên BlueToon. Bạn muốn tìm truyện gì?');
        }

        $missing = $this->missingNames($message, $titles);
        $help = $matchedIds === [] ? $this->helpArticles($lower) : [];

        if ($matchedIds === [] && $missing === [] && $previousComicIds !== []
            && preg_match('/(?<![\p{L}])(đó|này|trên|vừa rồi|nó|bộ đầu|bộ thứ|hai bộ|2 bộ)(?![\p{L}])/u', $lower)) {
            $matchedIds = $previousComicIds;
        }

        $suggesting = false;
        if ($matchedIds === [] && $help === []) {
            if ($missing !== []) {
                return $this->result(self::NOT_FOUND, 'Mình không tìm thấy truyện "'.implode('", "', $missing).'" trên BlueToon. Bạn thử kiểm tra lại tên hoặc mô tả nội dung bạn muốn đọc nhé.', missing: $missing);
            }

            $matchedIds = $this->searchByPreference($lower);
            $suggesting = preg_match(self::SUGGEST_PATTERN, $lower) === 1;
            $matchedIds = $suggesting ? $this->candidates($matchedIds) : $this->suggestable($matchedIds);
        }

        $list = count($matchedIds) === 1 && preg_match(self::LIST_PATTERN, $lower) === 1;
        if ($list) {
            $matchedIds = $this->relatedTo($matchedIds[0], $lower, $titles);
        }

        $comics = $this->metadata($matchedIds, $suggesting ? 200 : 600);

        if ($comics === [] && $help === []) {
            return $this->result(self::NOT_FOUND, 'Mình chưa tìm thấy truyện phù hợp trên BlueToon. Bạn thử cho mình tên truyện, thể loại hoặc mô tả rõ hơn nhé.', missing: $missing);
        }

        return $this->result(self::READY, null, $comics, $missing, $help, $list);
    }

    private function result(string $kind, ?string $reply, array $comics = [], array $missing = [], array $help = [], bool $list = false): array
    {
        return ['kind' => $kind, 'reply' => $reply, 'comics' => $comics, 'missing' => $missing, 'help' => $help, 'list' => $list];
    }

    private function lower(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($text)) ?? '');
    }

    private function words(string $text): string
    {
        return ' '.trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '').' ';
    }

    private function matchesAny(string $text, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, array{id:int,name:string}> longest names first */
    private function titleIndex(): array
    {
        $index = [];
        foreach (ComicCard::visible()->toBase()->get(['id', 'title', 'alternative_titles']) as $comic) {
            $names = array_merge([$comic->title], preg_split('/[,;|\/]+/u', (string) $comic->alternative_titles) ?: []);
            foreach ($names as $name) {
                $normalized = trim($this->words((string) $name));
                if (mb_strlen($normalized) >= 3) {
                    $index[] = ['id' => (int) $comic->id, 'name' => $normalized];
                }
            }
        }
        usort($index, fn ($a, $b) => mb_strlen($b['name']) <=> mb_strlen($a['name']));

        return $index;
    }

    /** @return array<int, int> comic ids in the order they appear in the message */
    private function matchTitles(string $lower, array $titles): array
    {
        $haystack = $this->words($lower);
        // Users often type without Vietnamese diacritics; only then compare folded forms.
        $unaccented = Str::ascii($lower) === $lower;
        $found = [];

        foreach ($titles as $entry) {
            $needle = ' '.($unaccented ? Str::ascii($entry['name']) : $entry['name']).' ';
            $position = mb_strpos($haystack, $needle);
            if ($position === false) {
                continue;
            }
            $found[$entry['id']] ??= $position;
            // Blank the matched span so a shorter title inside it does not match again.
            $haystack = str_replace($needle, ' '.str_repeat('#', mb_strlen($needle) - 2).' ', $haystack);
        }
        asort($found);

        return array_slice(array_keys($found), 0, self::MAX_COMICS);
    }

    /**
     * The matched comic plus those carrying its name as whole words: series parts first
     * ("Conan tập 1"), then other titles, then descriptions.
     *
     * @return array<int, int>
     */
    private function relatedTo(int $id, string $lower, array $titles): array
    {
        $unaccented = Str::ascii($lower) === $lower;
        $fold = fn (string $text) => $unaccented ? Str::ascii($text) : $text;
        $message = $this->words($lower);

        $name = collect($titles)->first(
            fn ($entry) => $entry['id'] === $id && str_contains($message, ' '.$fold($entry['name']).' ')
        )['name'] ?? null;
        if ($name === null) {
            return [$id];
        }
        $needle = ' '.$fold($name).' ';

        $ranked = ComicCard::visible()->toBase()
            ->get(['id', 'title', 'alternative_titles', 'description'])
            ->map(function ($comic) use ($id, $needle, $fold) {
                $title = $fold($this->words((string) $comic->title));
                $rank = match (true) {
                    (int) $comic->id === $id => 0,
                    str_starts_with($title, $needle) => 1,
                    str_contains($title.$fold($this->words((string) $comic->alternative_titles)), $needle) => 2,
                    str_contains($fold($this->words((string) $comic->description)), $needle) => 3,
                    default => null,
                };

                return ['id' => (int) $comic->id, 'rank' => $rank, 'title' => $title];
            })
            ->whereNotNull('rank')
            ->all();

        usort($ranked, fn ($a, $b) => $a['rank'] <=> $b['rank'] ?: strnatcmp($a['title'], $b['title']));

        return array_slice(array_column($ranked, 'id'), 0, self::MAX_COMICS);
    }

    /** Names the user clearly asked about that do not exist on the platform. */
    private function missingNames(string $message, array $titles): array
    {
        $candidates = [];

        if (preg_match_all('/["“«]([^"”»]{2,80})["”»]/u', $message, $quoted)) {
            $candidates = $quoted[1];
        } elseif (preg_match('/so sánh\s+(.+?)[?.!]*$/iu', trim($message), $compare)) {
            $candidates = preg_split('/\s*,\s*|\s+(?:và|với|vs\.?)\s+/iu', $compare[1]) ?: [];
        } elseif (preg_match('/(?:truyện|bộ)\s+(.{2,60}?)\s+(?:có nội dung|nội dung|nói về|kể về|của tác giả nào)/iu', $message, $about)) {
            $candidates = [$about[1]];
        }

        $knownTerms = null;
        $missing = [];
        foreach ($candidates as $candidate) {
            $name = trim(preg_replace('/^(?:truyện|bộ)\s+/iu', '', trim($candidate)) ?? '');
            $normalized = trim($this->words($name));
            if ($normalized === '' || mb_strlen($name) > 60
                || preg_match('/(?<![\p{L}])(đó|này|trên|kia|nào|gì|hai|2|ba|3)(?![\p{L}])/iu', $name)
                || $this->matchTitles(mb_strtolower($name), $titles) !== []) {
                continue;
            }
            $knownTerms ??= Genre::query()->pluck('name')->merge(Tag::query()->pluck('name'))
                ->map(fn ($term) => trim($this->words((string) $term)))->flip();
            if (! $knownTerms->has($normalized)) {
                $missing[] = $name;
            }
        }

        return array_slice(array_values(array_unique($missing)), 0, self::MAX_COMICS);
    }

    private function helpArticles(string $lower): array
    {
        if (! preg_match('/cách|làm sao|làm thế nào|thế nào|hướng dẫn|chính sách|quy định|điều kiện|bao nhiêu|ở đâu|được không|nạp coin|rút tiền/u', $lower)) {
            return [];
        }

        $help = [];
        foreach (self::HELP_TOPICS as $id => $pattern) {
            if (preg_match($pattern, $lower)) {
                $article = $this->systemAssistant->answer($id);
                $help[] = $article['title'].":\n".$article['answer'];
            }
        }

        return array_slice($help, 0, 3);
    }

    /** @return array<int, int> */
    private function searchByPreference(string $lower): array
    {
        $cleaned = trim(preg_replace('/\s+/u', ' ', preg_replace(self::FILLERS, ' ', $lower) ?? '') ?? '', " \t\n.,!?");
        $wantsSuggestion = (bool) preg_match('/gợi ý|đề xuất|giới thiệu|recommend|truyện (gì|nào)? ?hay/u', $lower);

        if (mb_strlen($cleaned) < 2) {
            return $wantsSuggestion
                ? ComicCard::visible()->orderByDesc('views_count')->orderByDesc('id')->limit(self::MAX_COMICS)->pluck('id')->all()
                : [];
        }

        // Comma separated wishes are searched one by one so each can contribute results.
        $scores = [];
        $terms = array_slice(array_filter(array_map('trim', preg_split('/[,;]+/u', $cleaned) ?: [])), 0, 6);
        foreach ($terms as $term) {
            foreach ($this->search->search($term, [], 20) as $hit) {
                $scores[$hit['id']] = ($scores[$hit['id']] ?? 0) + (float) $hit['score'];
            }
        }
        arsort($scores);

        return array_slice(array_keys($scores), 0, self::MAX_COMICS);
    }

    /**
     * Keyword hits first, then the most read comics, so the model can match a mood to titles,
     * descriptions and genres that share no words with the message.
     *
     * @param array<int, int> $hits
     * @return array<int, int>
     */
    private function candidates(array $hits): array
    {
        $popular = ComicCard::visible()->orderByDesc('views_count')->orderByDesc('id')
            ->whereNotIn('age_rating', self::UNSUGGESTED_AGE_RATINGS)
            ->limit(self::MAX_CANDIDATES)->pluck('id')->all();

        return array_slice(array_values(array_unique(array_merge($this->suggestable($hits), $popular))), 0, self::MAX_CANDIDATES);
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, int> the same order without comics that must not be suggested
     */
    private function suggestable(array $ids): array
    {
        $allowed = ComicCard::visible()->whereIn('id', $ids)
            ->whereNotIn('age_rating', self::UNSUGGESTED_AGE_RATINGS)->pluck('id')->flip();

        return array_values(array_filter($ids, fn ($id) => $allowed->has($id)));
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function metadata(array $ids, int $descriptionLimit = 600): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var Collection<int, Comic> $comics */
        $comics = ComicCard::visible()
            ->whereIn('id', $ids)
            ->with(['genres:id,name', 'tags:id,name'])
            ->withAvg('ratings', 'rating')
            ->withCount('ratings')
            ->get(['id', 'title', 'slug', 'cover_path', 'author_name', 'description'])
            ->keyBy('id');

        return collect($ids)->map(fn ($id) => $comics->get($id))->filter()->map(fn (Comic $comic) => [
            'card' => ComicCard::make($comic),
            'metadata' => [
                'id' => (int) $comic->id,
                'title' => $comic->title,
                'author' => $comic->author_name,
                'description' => $comic->description ? Str::limit($comic->description, $descriptionLimit) : null,
                'genres' => $comic->genres->pluck('name')->all(),
                'hashtags' => $comic->tags->pluck('name')->all(),
                'rating_average' => $comic->ratings_avg_rating !== null ? round((float) $comic->ratings_avg_rating, 1) : null,
                'rating_count' => (int) $comic->ratings_count,
            ],
        ])->values()->all();
    }
}
