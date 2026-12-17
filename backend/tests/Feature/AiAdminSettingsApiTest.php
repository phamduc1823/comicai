<?php

namespace Tests\Feature;

use App\Models\AiPostRequest;
use App\Models\ChatbotRequest;
use App\Models\CoinTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AI\AiFeatureSettings;
use App\Services\AI\AiProviderManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiAdminSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests describe one model; switching models is covered by AiModelChainTest.
        Config::set('ai.text_models.models', ['gemini-3.5-flash-lite']);
        Config::set('ai.enabled', true);
        Config::set('ai.gemini.api_key', 'mock-only-test-key-never-real');
        Config::set('ai.quota.features.search.rpm_limit', 20);
    }

    private function save(string $feature, array $values): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->putJson('/api/admin/settings/ai', ['features' => [$feature => $values + [
            'enabled' => true, 'price' => 5, 'free_limit' => 1, 'free_reset_hours' => 0,
        ]]])->assertOk();
    }

    private function reader(int $coins = 20): User
    {
        $user = User::factory()->create(['role' => 'reader']);
        Wallet::create(['user_id' => $user->id, 'balance' => $coins, 'withdrawable_balance' => 0]);

        return $user;
    }

    private function fakeClues(int $status = 200): void
    {
        Http::fake(['*:generateContent' => Http::response($status === 200 ? [
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode(['keywords' => ['kiếm']])]]],
                'finishReason' => 'STOP',
            ]],
        ] : ['error' => ['code' => $status]], $status), '*' => Http::response([], 500)]);
    }

    public function test_only_admins_read_and_change_settings(): void
    {
        $this->getJson('/api/admin/settings/ai')->assertUnauthorized();
        $this->actingAs($this->reader())->getJson('/api/admin/settings/ai')->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $response = $this->actingAs($admin)->getJson('/api/admin/settings/ai')->assertOk();
        $this->assertSame(['search', 'chatbot', 'post_generator'], array_column($response->json('data.features'), 'key'));
        $this->assertStringNotContainsString('mock-only-test-key', $response->getContent());

        $this->actingAs($admin)->putJson('/api/admin/settings/ai', ['features' => ['chatbot' => [
            'enabled' => true, 'price' => 0, 'free_limit' => 1, 'free_reset_hours' => 0,
        ]]])->assertUnprocessable();
    }

    public function test_the_admin_switch_wins_over_the_env_flag(): void
    {
        $manager = app(AiProviderManager::class);
        Config::set('ai.features.chatbot', false);
        $this->assertFalse($manager->isFeatureEnabled('chatbot'));

        $this->save('chatbot', ['enabled' => true, 'price' => 20]);
        $this->assertTrue($manager->isFeatureEnabled('chatbot'));
        $this->assertSame(20, app(AiFeatureSettings::class)->price('chatbot'));

        $this->save('chatbot', ['enabled' => false]);
        $this->assertFalse($manager->isFeatureEnabled('chatbot'));
    }

    public function test_search_charges_coin_after_the_free_turn_and_not_for_a_repeat_of_the_same_question(): void
    {
        $this->save('search', ['price' => 5]);
        $this->fakeClues();
        $user = $this->reader(12);
        $search = fn (string $q) => $this->actingAs($user)->getJson('/api/ai-search?mode=ai&reuse=1&q='.urlencode($q))->assertOk();

        $search('kiếm khách')->assertJsonPath('meta.charged', 0)->assertJsonPath('meta.remaining_free_today', 0);
        $search('học viện phép thuật')->assertJsonPath('meta.charged', 5);
        $search('học viện phép thuật')->assertJsonPath('meta.charged', 0);
        $this->assertSame(7, Wallet::where('user_id', $user->id)->value('balance'));

        $search('đấu trường')->assertJsonPath('meta.charged', 5);
        $search('ma pháp sư')->assertJsonPath('meta.charged', 0)->assertJsonPath('meta.insufficient_coins', true);
        $this->assertSame(2, Wallet::where('user_id', $user->id)->value('balance'));

        $this->actingAs($user)->getJson('/api/ai-search/status')->assertOk()
            ->assertJsonPath('data.price', 5)->assertJsonPath('data.balance', 2)->assertJsonPath('data.free_remaining', 0);
    }

    public function test_a_failed_paid_search_is_refunded(): void
    {
        $this->save('search', ['price' => 5, 'free_limit' => 0]);
        $this->fakeClues(503);
        $user = $this->reader(20);

        $this->actingAs($user)->getJson('/api/ai-search?mode=ai&q=kiem+khach')->assertOk()
            ->assertJsonPath('meta.charged', 0)->assertJsonPath('meta.ai_used', false);

        $this->assertSame(20, Wallet::where('user_id', $user->id)->value('balance'));
        $this->assertSame(1, CoinTransaction::where('type', 'ai_usage_refund')->count());
    }

    public function test_the_free_turn_comes_back_after_the_configured_hours(): void
    {
        $this->save('search', ['free_reset_hours' => 48]);
        $this->fakeClues();
        $user = $this->reader(20);
        $search = fn (string $q) => $this->actingAs($user)->getJson('/api/ai-search?mode=ai&q='.urlencode($q))->assertOk();

        $search('kiếm khách')->assertJsonPath('meta.charged', 0);
        $this->travel(30)->hours();
        $search('học viện')->assertJsonPath('meta.charged', 5);
        $this->travel(19)->hours();
        $search('đấu trường')->assertJsonPath('meta.charged', 0);
    }

    public function test_the_free_window_and_limit_apply_to_chat_and_post_requests(): void
    {
        $settings = app(AiFeatureSettings::class);
        $this->save('chatbot', ['free_limit' => 2, 'free_reset_hours' => 1440]);
        $user = $this->reader();
        $request = new ChatbotRequest;
        $request->forceFill([
            'user_id' => $user->id, 'client_request_id' => 'old', 'message_hash' => str_repeat('a', 64),
            'quota_date' => now()->subDays(40)->toDateString(), 'free_slot' => 1, 'charge_type' => 'free',
            'status' => 'completed', 'created_at' => now()->subDays(40),
        ])->save();

        $count = fn () => $settings->scopeUsedFree(ChatbotRequest::query(), 'chatbot', $user->id, now()->toDateString())->count();
        $this->assertSame(1, $count());
        $this->assertSame(2, $settings->freeLimit('chatbot'));
        $this->travel(21)->days();
        $this->assertSame(0, $count());
        $this->assertSame(0, AiPostRequest::count());
    }
}
