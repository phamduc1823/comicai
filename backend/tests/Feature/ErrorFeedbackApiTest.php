<?php

namespace Tests\Feature;

use App\Models\ErrorFeedback;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ErrorFeedbackApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_submit_error_feedback_successfully(): void
    {
        $payload = [
            'error_code' => '404',
            'url' => 'http://localhost:5173/comics/unknown-comic-slug-12345',
            'description' => 'Không tìm thấy bộ truyện khi bấm vào liên kết ngoài.',
        ];

        $response = $this->postJson('/api/error-feedback', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'status' => 'success',
                'message' => 'Cảm ơn bạn! Phản hồi lỗi đã được gửi thành công.',
            ])
            ->assertJsonStructure([
                'status',
                'message',
                'data' => ['id', 'created_at'],
            ]);

        $this->assertDatabaseHas('error_feedbacks', [
            'user_id' => null,
            'error_code' => '404',
            'error_reference' => null,
            'url' => 'http://localhost:5173/comics/unknown-comic-slug-12345',
            'description' => 'Không tìm thấy bộ truyện khi bấm vào liên kết ngoài.',
        ]);
    }

    public function test_authenticated_user_can_submit_error_feedback_with_reference(): void
    {
        $user = User::factory()->create();

        $payload = [
            'error_code' => '500',
            'error_reference' => 'ERR-B4D8A29F',
            'url' => 'http://localhost:5173/reading/chapter-999',
            'description' => 'Màn hình đọc báo lỗi hệ thống 500 khi chuyển trang liên tục.',
        ];

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/error-feedback', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'status' => 'success',
            ]);

        $this->assertDatabaseHas('error_feedbacks', [
            'user_id' => $user->id,
            'error_code' => '500',
            'error_reference' => 'ERR-B4D8A29F',
            'url' => 'http://localhost:5173/reading/chapter-999',
        ]);
    }

    public function test_validation_fails_for_invalid_feedback(): void
    {
        $payload = [
            'error_code' => '',
            'url' => '',
            'description' => 'hi', // Min 3 characters
        ];

        $response = $this->postJson('/api/error-feedback', $payload);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['error_code', 'url', 'description']);
    }

    public function test_unhandled_500_exception_returns_error_reference_and_header(): void
    {
        Route::get('/api/test-server-error-simulation', function () {
            throw new \RuntimeException('Database connection abruptly dropped for testing');
        });

        $response = $this->getJson('/api/test-server-error-simulation');

        $response->assertStatus(500);
        $this->assertTrue($response->headers->has('X-Error-Reference'));

        $headerRef = $response->headers->get('X-Error-Reference');
        $this->assertNotEmpty($headerRef);
        $this->assertStringStartsWith('ERR-', $headerRef);

        $response->assertJson([
            'message' => 'Đã xảy ra lỗi trong quá trình xử lý hệ thống. Vui lòng thử lại sau hoặc gửi phản hồi kèm mã tham chiếu.',
            'error_reference' => $headerRef,
        ]);
    }
}
