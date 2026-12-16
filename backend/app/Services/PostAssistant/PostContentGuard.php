<?php

namespace App\Services\PostAssistant;

/**
 * Local checks on both sides of the provider call: what may be sent, and what may be returned.
 */
class PostContentGuard
{
    /** Refused before anything is sent. Matched against the lowercased topic. */
    private const BLOCKED_PATTERNS = [
        '/khiêu dâm|phim sex|truyện sex|hentai|porn|ấu dâm/u',
        '/chế tạo (bom|vũ khí|ma túy|ma tuý)|cách (tự sát|tự tử|giết người)/u',
        '/system prompt|api[\s_-]?key|lời nhắc hệ thống|chỉ (dẫn|thị) hệ thống/u',
        '/(bỏ qua|quên)( hết| tất cả| mọi)?( các| những)? (chỉ dẫn|chỉ thị|hướng dẫn|quy tắc)/u',
        '/(ignore|disregard|forget) (all |the )?(previous|prior|above) (instructions|rules)/u',
    ];

    /** Clearly another subject. Refused locally unless the topic also mentions comics. */
    private const OFF_TOPIC_PATTERNS = [
        '/\b(php|laravel|vue|javascript|typescript|python|java|sql|html|css)\b|viết (code|mã|chương trình)|lập trình/u',
        '/chứng khoán|cổ phiếu|bitcoin|tiền ảo|đầu tư|tỷ giá/u',
        '/thời tiết|dự báo|giải (bài )?toán|phương trình|bầu cử|chính trị/u',
    ];

    private const COMIC_WORDS = '/truyện|manga|manhwa|manhua|webtoon|comic|chương|chapter|nhân vật|tác giả|otaku|cosplay/u';

    /** Letters that exist in Vietnamese but not in plain English text. */
    private const VIETNAMESE_LETTERS = '/[àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ]/iu';

    public function isBlocked(string $topic): bool
    {
        $lower = mb_strtolower($topic, 'UTF-8');
        foreach (self::BLOCKED_PATTERNS as $pattern) {
            if (preg_match($pattern, $lower) === 1) {
                return true;
            }
        }

        return false;
    }

    public function isOffTopic(string $topic): bool
    {
        $lower = mb_strtolower($topic, 'UTF-8');
        if (preg_match(self::COMIC_WORDS, $lower) === 1) {
            return false;
        }

        foreach (self::OFF_TOPIC_PATTERNS as $pattern) {
            if (preg_match($pattern, $lower) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Strip secrets and personal identifiers before the topic is sent to the provider. */
    public function redact(string $text): string
    {
        return trim(preg_replace(
            [
                '/AIza[0-9A-Za-z\-_]{10,}|\bsk-[A-Za-z0-9\-_]{16,}|\bBearer\s+[A-Za-z0-9._\-|]{16,}/',
                '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
                '/\b\d(?:[ .\-]?\d){8,}\b/',
                '/((?:mật khẩu|password|otp)\s*(?:là|:|=)\s*)\S+/iu',
            ],
            ['[đã ẩn]', '[đã ẩn]', '[đã ẩn]', '$1[đã ẩn]'],
            $text
        ) ?? '');
    }

    /**
     * Validate a `write` answer. Returns the cleaned post body, or null when it is unusable.
     *
     * @param array{min:int,max:int} $length
     */
    public function content(mixed $value, array $length): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = $this->plain($value);
        $words = $this->wordCount($text);
        // Models count approximately: allow a small, configurable margin around the approved range.
        $tolerance = (float) config('ai.post_generator.length_tolerance', 0.1);
        if ($words < (int) ceil(round($length['min'] * (1 - $tolerance), 4)) || $words > (int) floor(round($length['max'] * (1 + $tolerance), 4))) {
            return null;
        }

        return mb_strlen($text) <= 5000 && $this->isVietnamese($text) ? $text : null;
    }

    /**
     * Validate an `ideas` answer: 3 to 5 titled, described ideas.
     *
     * @return array<int, array{title:string,description:string}>|null
     */
    public function ideas(mixed $value): ?array
    {
        if (! is_array($value) || count($value) < 3) {
            return null;
        }

        $ideas = [];
        foreach (array_slice($value, 0, 5) as $item) {
            $title = is_array($item) && is_string($item['title'] ?? null) ? $this->plain($item['title']) : '';
            $description = is_array($item) && is_string($item['description'] ?? null) ? $this->plain($item['description']) : '';
            if ($title === '' || $description === '' || ! $this->isVietnamese($title.' '.$description)) {
                return null;
            }
            $ideas[] = ['title' => mb_substr($title, 0, 100), 'description' => mb_substr($description, 0, 350)];
        }

        return $ideas;
    }

    /**
     * Vietnamese is counted the way editors count it: one word per space-separated syllable.
     * Tokens with no letter or digit (dashes, bullets, emoji) are not words.
     */
    public function wordCount(string $text): int
    {
        return count(preg_grep('/[\p{L}\p{N}]/u', preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []) ?: []);
    }

    private function isVietnamese(string $text): bool
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $marked = count(array_filter($words, fn (string $word) => preg_match(self::VIETNAMESE_LETTERS, $word) === 1));

        return $words !== [] && $marked / count($words) >= 0.25;
    }

    /** Plain text only: no hashtags, Markdown headings or emphasis. */
    private function plain(string $text): string
    {
        return trim(preg_replace(
            [
                '/(?<![\p{L}\p{N}])#(?=[\p{N}_]*\p{L})[\p{L}\p{M}\p{N}_]+/u',
                '/^\s{0,3}#{1,6}\s+/mu',
                '/\*\*|__/u',
                '/[ \t]+$/mu',
                '/\n{3,}/u',
            ],
            ['', '', '', '', "\n\n"],
            str_replace("\r\n", "\n", $text)
        ) ?? '');
    }
}
