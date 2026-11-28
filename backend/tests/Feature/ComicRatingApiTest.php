<?php

namespace Tests\Feature;

use App\Models\Comic;
use App\Models\ComicRating;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComicRatingApiTest extends TestCase
{
    use RefreshDatabase;

    private function createApprovedComic(string $slug = 'dai-quan-gia-la-ma-hoang', string $title = 'Đại Quản Gia Là Ma Hoàng'): Comic
    {
        $creator = User::factory()->create(['role' => 'creator']);

        $comic = new Comic([
            'title' => $title,
            'slug' => $slug,
            'author_name' => 'Tác giả A',
            'user_id' => $creator->id,
            'description' => 'Mô tả truyện kiểm thử',
            'cover_path' => 'covers/test.jpg',
            'status' => 'ongoing',
        ]);
        $comic->approval_status = 'approved';
        $comic->views_count = 100;
        $comic->follows_count = 50;
        $comic->save();

        return $comic;
    }

    public function test_user_can_submit_valid_rating_1_to_5_stars(): void
    {
        $comic = $this->createApprovedComic();
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        // User 1 rates 1 star
        $response1 = $this->actingAs($user1, 'sanctum')->postJson("/api/comics/{$comic->slug}/rating", [
            'rating' => 1,
        ]);

        $response1->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'comic_id' => $comic->id,
                    'rating_average' => 1.0,
                    'ratings_count' => 1,
                    'user_rating' => 1,
                ],
            ]);

        $this->assertDatabaseHas('comic_ratings', [
            'comic_id' => $comic->id,
            'user_id' => $user1->id,
            'rating' => 1,
        ]);

        // User 2 rates 5 stars
        $response2 = $this->actingAs($user2, 'sanctum')->postJson("/api/comics/{$comic->id}/rating", [
            'rating' => 5,
        ]);

        $response2->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'comic_id' => $comic->id,
                    'rating_average' => 3.0,
                    'ratings_count' => 2,
                    'user_rating' => 5,
                ],
            ]);
    }

    public function test_rating_must_be_between_1_and_5(): void
    {
        $comic = $this->createApprovedComic();
        $user = User::factory()->create();

        // Rating 0 is rejected
        $this->actingAs($user, 'sanctum')->postJson("/api/comics/{$comic->slug}/rating", [
            'rating' => 0,
        ])->assertStatus(422)->assertJsonValidationErrors(['rating']);

        // Rating 6 is rejected
        $this->actingAs($user, 'sanctum')->postJson("/api/comics/{$comic->slug}/rating", [
            'rating' => 6,
        ])->assertStatus(422)->assertJsonValidationErrors(['rating']);

        // Non-integer is rejected
        $this->actingAs($user, 'sanctum')->postJson("/api/comics/{$comic->slug}/rating", [
            'rating' => 'invalid_stars',
        ])->assertStatus(422)->assertJsonValidationErrors(['rating']);
    }

    public function test_guest_cannot_submit_rating(): void
    {
        $comic = $this->createApprovedComic();

        $response = $this->postJson("/api/comics/{$comic->slug}/rating", [
            'rating' => 5,
        ]);

        $response->assertStatus(401);
    }

    public function test_user_updating_rating_does_not_increase_count(): void
    {
        $comic = $this->createApprovedComic();
        $user = User::factory()->create();

        // First rating: 4 stars
        $this->actingAs($user, 'sanctum')->postJson("/api/comics/{$comic->slug}/rating", [
            'rating' => 4,
        ])->assertStatus(200)->assertJson([
            'data' => [
                'rating_average' => 4.0,
                'ratings_count' => 1,
                'user_rating' => 4,
            ],
        ]);

        $this->assertDatabaseCount('comic_ratings', 1);

        // Update rating: 2 stars
        $this->actingAs($user, 'sanctum')->postJson("/api/comics/{$comic->slug}/rating", [
            'rating' => 2,
        ])->assertStatus(200)->assertJson([
            'data' => [
                'rating_average' => 2.0,
                'ratings_count' => 1,
                'user_rating' => 2,
            ],
        ]);

        // Still exactly 1 record in database
        $this->assertDatabaseCount('comic_ratings', 1);
        $this->assertDatabaseHas('comic_ratings', [
            'comic_id' => $comic->id,
            'user_id' => $user->id,
            'rating' => 2,
        ]);
    }

    public function test_rating_average_calculation_precision(): void
    {
        $comic = $this->createApprovedComic();

        // 6 users rate 4 stars
        for ($i = 0; $i < 6; $i++) {
            $u = User::factory()->create();
            ComicRating::create([
                'comic_id' => $comic->id,
                'user_id' => $u->id,
                'rating' => 4,
            ]);
        }

        // 5 users rate 3 stars
        for ($i = 0; $i < 5; $i++) {
            $u = User::factory()->create();
            ComicRating::create([
                'comic_id' => $comic->id,
                'user_id' => $u->id,
                'rating' => 3,
            ]);
        }

        // Total score = 6*4 + 5*3 = 39. Total users = 11. Average = 39/11 = 3.54545... -> 3.5
        $response = $this->getJson("/api/comics/{$comic->slug}");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'rating_average' => 3.5,
                    'ratings_count' => 11,
                ],
            ]);
    }

    public function test_comic_without_ratings_returns_null_average_and_zero_count(): void
    {
        $comic = $this->createApprovedComic('chua-co-danh-gia');

        $response = $this->getJson("/api/comics/{$comic->slug}");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'rating_average' => null,
                    'ratings_count' => 0,
                ],
            ]);
    }

    public function test_comic_detail_includes_authenticated_user_rating(): void
    {
        $comic = $this->createApprovedComic();
        $user = User::factory()->create();

        ComicRating::create([
            'comic_id' => $comic->id,
            'user_id' => $user->id,
            'rating' => 5,
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson("/api/comics/{$comic->slug}");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'rating_average' => 5.0,
                    'ratings_count' => 1,
                    'user_rating' => 5,
                ],
            ]);
    }

    public function test_comic_list_includes_rating_average_and_ratings_count(): void
    {
        $comic = $this->createApprovedComic('truyen-co-rating');
        $user = User::factory()->create();

        ComicRating::create([
            'comic_id' => $comic->id,
            'user_id' => $user->id,
            'rating' => 4,
        ]);

        $response = $this->getJson('/api/comics');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'title',
                        'slug',
                        'rating_average',
                        'ratings_count',
                    ],
                ],
            ]);

        $item = collect($response->json('data'))->firstWhere('id', $comic->id);
        $this->assertNotNull($item);
        $this->assertEquals(4.0, $item['rating_average']);
        $this->assertEquals(1, $item['ratings_count']);
    }

    public function test_cannot_rate_unapproved_or_non_existent_comic(): void
    {
        $user = User::factory()->create();

        // Non-existent comic
        $this->actingAs($user, 'sanctum')->postJson('/api/comics/non-existent-comic-slug/rating', [
            'rating' => 5,
        ])->assertStatus(404);

        // Draft comic
        $draftComic = Comic::create([
            'title' => 'Bản nháp',
            'slug' => 'ban-nhap-chua-duyet',
            'author_name' => 'Tác giả B',
            'user_id' => $user->id,
            'description' => 'Mô tả bản nháp',
            'cover_path' => 'covers/draft.jpg',
            'status' => 'ongoing',
            'approval_status' => 'draft',
        ]);

        $this->actingAs($user, 'sanctum')->postJson("/api/comics/{$draftComic->slug}/rating", [
            'rating' => 5,
        ])->assertStatus(404);
    }
}
