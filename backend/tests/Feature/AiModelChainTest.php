<?php

namespace Tests\Feature;

use App\Models\CoinTransaction;
use App\Models\Comic;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** AI search, AI chat and the post writer share one list of models and switch when one fails. */
class AiModelChainTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [
        'gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3-flash-preview', 'gemini-3.6-flash',
        'gemini-3.8-flash', 'gemini-4-hydrogen', 'gemma-4-31b-it', 'gemma-4-26b-a4b-it',
    ];

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Config::set('ai.enabled', true);
        foreach (['search', 'chatbot', 'post_generator'] as $feature) {
            Config::set("ai.features.{$feature}", true);
        }
        Config::set('ai.gemini.api_key', 'test-key');
        Config::set('ai.gemini.models.experimental_enabled', true);
        Config::set('ai.quota.features.search.rpm_limit', 50);
        Config::set('ai.quota.features.search.free_daily_limit', 1);
        $this->reader = User::factory()->create(['role' => 'reader']);
        Wallet::updateOrCreate(['user_id' => $this->reader->id], ['balance' => 20, 'withdrawable_balance' => 0]);
        Comic::forceCreate([
            'user_id' => User::factory()->create(['role' => 'creator'])->id,
            'title' => 'Conan', 'slug' => 'conan', 'cover_path' => 'covers/conan.webp', 'description' => 'Thám tử nhí phá án.', 'author_name' => 'Gosho',
            'status' => 'ongoing', 'approval_status' => 'approved', 'age_rating' => 'all',
        ]);
    }

    private function ok(array $json)
    {
        return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($json)]]], 'finishReason' => 'STOP']]]);
    }

    private function clues()
    {
        return $this->ok(['series' => 'Conan', 'characters' => ['Conan'], 'keywords' => ['Conan'], 'search_intent' => 'comic']);
    }

    private function search(string $q = 'cậu bé thám tử nhí phá án')
    {
        return $this->actingAs($this->reader)->getJson('/api/ai-search?mode=ai&q='.urlencode($q))->assertOk();
    }

    /** @return array<int, string> text models called so far, in order */
    private function called(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0]->url())
            ->filter(fn (string $url) => str_contains($url, ':generateContent'))
            ->map(fn (string $url) => Str::between($url, 'models/', ':'))->values()->all();
    }

    private function balance(): int
    {
        return (int) Wallet::where('user_id', $this->reader->id)->value('balance');
    }

    public function test_search_moves_on_when_models_are_busy_or_hang(): void
    {
        $hung = false;
        Http::fake([
            '*gemini-3.5-flash-lite:*' => Http::response([], 503),
            '*gemini-3.1-flash-lite:*' => function () use (&$hung) {
                $hung = true;
                throw new ConnectionException('timed out');
            },
            '*gemini-3-flash-preview:*' => $this->clues(),
            '*' => Http::response([], 500),
        ]);

        $this->search()->assertJsonPath('meta.ai_used', true)->assertJsonPath('meta.is_fallback', false);

        // A call that never got an answer is not in the recorded list.
        $this->assertTrue($hung);
        $this->assertSame(['gemini-3.5-flash-lite', 'gemini-3-flash-preview'], $this->called());
    }

    public function test_all_three_features_try_the_same_models_in_the_same_order(): void
    {
        $calls = [
            fn () => $this->search(),
            fn () => $this->actingAs($this->reader)->postJson('/api/chatbot/message', ['message' => 'Conan nói về gì?', 'client_request_id' => 'chain-chat-1']),
            fn () => $this->actingAs($this->reader)->postJson('/api/ai/post-assistant/generate', [
                'mode' => 'write', 'topic' => 'Cảm nhận về truyện Conan', 'style' => 'natural', 'length' => 'short', 'client_request_id' => 'chain-post-1',
            ]),
        ];

        foreach ($calls as $call) {
            cache()->flush();
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response([], 500)]);
            $response = $call();
            $this->assertSame(self::ALL, $this->called(), $response->getContent());
        }
        $this->assertSame(20, $this->balance());
    }

    public function test_a_model_that_just_failed_is_tried_last_next_time(): void
    {
        Http::fake([
            '*gemini-3.5-flash-lite:*' => Http::response([], 503),
            '*gemini-3.1-flash-lite:*' => $this->clues(),
            '*' => Http::response([], 500),
        ]);

        $this->search();
        $this->search('truyện trinh thám học đường');

        $this->assertSame(['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.1-flash-lite'], $this->called());
    }

    public function test_a_paid_search_is_charged_once_whatever_the_number_of_models(): void
    {
        Config::set('ai.quota.features.search.free_daily_limit', 0);
        Http::fake([
            '*gemini-3.5-flash-lite:*' => Http::response([], 503),
            '*gemini-3.1-flash-lite:*' => Http::response([], 429),
            '*gemini-3-flash-preview:*' => $this->clues(),
            '*' => Http::response([], 500),
        ]);

        $this->search()->assertJsonPath('meta.ai_used', true);

        $this->assertSame(15, $this->balance());
        $this->assertSame(1, CoinTransaction::where('type', 'ai_usage_debit')->count());
    }

    public function test_a_paid_search_is_refunded_when_every_model_fails(): void
    {
        Config::set('ai.quota.features.search.free_daily_limit', 0);
        Http::fake(['*' => Http::response([], 500)]);

        $this->search()->assertJsonPath('meta.ai_used', false)->assertJsonPath('meta.is_fallback', true);

        $this->assertSame(20, $this->balance());
        $this->assertSame(1, CoinTransaction::where('type', 'ai_usage_refund')->count());
    }

    public function test_search_skips_a_model_out_of_quota(): void
    {
        Config::set('ai.quota.global_daily_cap', ['gemini-3.5-flash-lite' => 0, 'gemini-3.1-flash-lite' => 0]);
        Http::fake(['*:generateContent' => $this->clues(), '*' => Http::response([], 500)]);

        $this->search()->assertJsonPath('meta.ai_used', true);

        $this->assertSame(['gemini-3-flash-preview'], $this->called());
    }

    public function test_search_does_not_retry_a_safety_block_or_a_bad_key(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['promptFeedback' => ['blockReason' => 'SAFETY']])
            ->push(['error' => ['details' => [['reason' => 'API_KEY_INVALID']]]], 400)
            ->whenEmpty(Http::response([], 500))]);

        $this->search();
        $this->search('truyện trinh thám học đường');

        $this->assertCount(2, $this->called());
    }

    public function test_the_answer_is_read_past_a_thinking_part(): void
    {
        Http::fake(['*:generateContent' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
            ['text' => 'Để xem nào', 'thought' => true],
            ['text' => json_encode(['keywords' => ['Conan'], 'search_intent' => 'comic'])],
        ]]]]]), '*' => Http::response([], 500)]);

        $this->search()->assertJsonPath('meta.ai_used', true);
        $this->assertCount(1, $this->called());
    }
}
