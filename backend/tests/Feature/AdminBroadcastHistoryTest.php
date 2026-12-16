<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminBroadcastHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_has_one_entry_per_send_with_its_audience_and_counts(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        User::factory()->count(3)->create(['role' => 'reader', 'is_active' => true]);
        $payload = ['title' => 'Thông báo', 'message' => 'Bảo trì hệ thống', 'target_audience' => 'readers'];

        $this->actingAs($admin)->postJson('/api/admin/notifications/broadcast', $payload)->assertOk();
        $this->actingAs($admin)->postJson('/api/admin/notifications/broadcast', $payload)->assertOk();

        $response = $this->actingAs($admin)->getJson('/api/admin/notifications/broadcasts')->assertOk();

        $response->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.recipients_count', 3)
            ->assertJsonPath('data.0.read_count', 0)
            ->assertJsonPath('data.0.target_audience', 'readers')
            ->assertJsonPath('data.0.body', 'Bảo trì hệ thống');
    }
}
