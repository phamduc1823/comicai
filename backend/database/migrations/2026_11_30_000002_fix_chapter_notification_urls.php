<?php

use App\Models\Chapter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Fixes legacy notification URLs for chapter comments from /comics/:comic_id/read/:chapter_id
     * to canonical format /comics/:slug/chapters/:chapter_number.
     */
    public function up(): void
    {
        $notifications = DB::table('notifications')
            ->where('data', 'like', '%read%')
            ->get(['id', 'data']);

        foreach ($notifications as $record) {
            $data = json_decode($record->data, true);
            if (! is_array($data)) {
                continue;
            }

            $url = $data['target']['url'] ?? '';
            // Match pattern like /comics/10/read/10 or /comics/abc/read/10
            if (preg_match('#^/comics/([^/]+)/read/(\d+)$#', $url, $matches)) {
                $comicParam = $matches[1];
                $chapterId = (int) $matches[2];

                $chapter = Chapter::with('comic')->find($chapterId);
                if ($chapter && $chapter->comic) {
                    $slug = $chapter->comic->slug ?? $comicParam;
                    $chapterNumber = (int) (float) $chapter->chapter_number;
                    $canonicalUrl = "/comics/{$slug}/chapters/{$chapterNumber}";

                    $data['target']['url'] = $canonicalUrl;
                    $data['target']['comic_slug'] = $slug;
                    $data['target']['chapter_number'] = $chapterNumber;
                    $data['comic_slug'] = $slug;
                    $data['chapter_number'] = $chapterNumber;

                    DB::table('notifications')
                        ->where('id', $record->id)
                        ->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // No-op: Canonical URLs do not need to be reverted back to broken URLs.
    }
};
