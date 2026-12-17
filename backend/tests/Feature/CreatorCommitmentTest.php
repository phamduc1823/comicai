<?php

namespace Tests\Feature;

use App\Models\CreatorApplication;
use App\Models\User;
use App\Services\PhoneVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CreatorCommitmentTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        config(['phone_otp.driver' => 'demo']);
        $this->reader = User::factory()->create(['role' => 'reader', 'is_active' => true]);
    }

    private function payload(array $override = []): array
    {
        return [
            'pen_name' => 'Tác Giả Thử',
            'bio' => 'Giới thiệu',
            'reason' => 'Lý do',
            'phone' => '+84 912 345 678',
            'accept_commitment' => true,
            'accept_revenue' => true,
            'consent_phone' => true,
            ...$override,
        ];
    }

    public function test_phone_and_commitments_are_required(): void
    {
        $this->actingAs($this->reader)
            ->postJson('/api/creator-applications', ['pen_name' => 'Tác Giả', 'bio' => 'a', 'reason' => 'b'])
            ->assertStatus(422)->assertJsonValidationErrors(['phone', 'accept_commitment', 'accept_revenue', 'consent_phone']);
        $this->postJson('/api/creator-applications', $this->payload(['phone' => '12345', 'accept_commitment' => false]))
            ->assertStatus(422)->assertJsonValidationErrors(['phone', 'accept_commitment']);
        $this->postJson('/api/creator-applications', $this->payload(['accept_revenue' => false]))
            ->assertStatus(422)->assertJsonValidationErrors(['accept_revenue'])->assertJsonMissingValidationErrors(['phone', 'accept_commitment']);
    }

    public function test_published_policy_matches_the_configured_numbers(): void
    {
        $path = base_path('../frontend/src/content/creatorPolicy.ts');
        if (! is_file($path)) {
            $this->markTestSkipped('Không có mã nguồn giao diện để đối chiếu.');
        }
        $policy = file_get_contents($path);
        $share = config('vip.revenue_share.creator_share_rate') / 100;
        $vnd = fn (string $key) => number_format(config($key), 0, ',', '.');

        foreach ([
            "CREATOR_POLICY_VERSION = '".config('legal.creator_policy_version')."'",
            "Người đăng truyện nhận {$share}% giá bán. BlueToon giữ ".(100 - $share).'%',
            'từ '.config('vip.comic_pricing.min_price').' đến '.config('vip.comic_pricing.max_price').' Coin',
            '1 Coin = '.$vnd('coin.rate').' đồng',
            'tối thiểu '.$vnd('coin.withdrawal.min_vnd').' đồng',
            'tối đa '.config('coin.withdrawal.max_pending_requests').' yêu cầu rút tiền',
        ] as $expected) {
            $this->assertStringContainsString($expected, $policy);
        }
        $this->assertSame(0, config('coin.withdrawal.fee_vnd'));
    }

    public function test_phone_must_be_verified_with_the_right_code_and_number(): void
    {
        $this->actingAs($this->reader)->postJson('/api/creator-applications', $this->payload())
            ->assertStatus(422)->assertJsonPath('error_code', 'PHONE_NOT_VERIFIED');

        $code = $this->postJson('/api/creator-applications/phone/send-code', ['phone' => '0912345678'])->assertOk()->json('demo_code');
        $wrong = $code === '000000' ? '111111' : '000000';
        $verify = '/api/creator-applications/phone/verify';
        $this->postJson($verify, ['phone' => '0912345678', 'code' => $wrong])->assertStatus(422)->assertJsonPath('error_code', 'OTP_INVALID');
        $this->postJson($verify, ['phone' => '0987654321', 'code' => $code])->assertStatus(422)->assertJsonPath('error_code', 'OTP_EXPIRED');
        $this->postJson($verify, ['phone' => '0912345678', 'code' => $code])->assertOk();

        $this->postJson('/api/creator-applications', $this->payload(['phone' => '0987654321']))
            ->assertStatus(422)->assertJsonPath('error_code', 'PHONE_NOT_VERIFIED');
        $this->postJson('/api/creator-applications', $this->payload())->assertStatus(201);
    }

    public function test_code_is_locked_after_too_many_wrong_attempts(): void
    {
        $service = app(PhoneVerificationService::class);
        $code = $service->sendCode($this->reader, '0912345678');
        $wrong = $code === '000000' ? '111111' : '000000';
        foreach (range(1, 5) as $_) {
            rescue(fn () => $service->verifyCode($this->reader, '0912345678', $wrong), report: false);
        }
        rescue(fn () => $service->verifyCode($this->reader, '0912345678', $code), report: false);
        $this->assertNull($service->verifiedAt($this->reader, '0912345678'));
    }

    public function test_wrong_codes_do_not_use_up_the_resend_limit(): void
    {
        $this->actingAs($this->reader);
        $send = '/api/creator-applications/phone/send-code';
        $code = $this->postJson($send, ['phone' => '0912345678'])->assertOk()->json('demo_code');
        $wrong = $code === '000000' ? '111111' : '000000';
        foreach (range(1, 3) as $_) {
            $this->postJson('/api/creator-applications/phone/verify', ['phone' => '0912345678', 'code' => $wrong])->assertStatus(422);
        }
        $this->postJson($send, ['phone' => '0912345678'])->assertOk();
        $this->postJson($send, ['phone' => '0912345678'])->assertOk();
        $this->postJson($send, ['phone' => '0912345678'])->assertStatus(429);
    }

    public function test_code_needs_verified_email_and_configured_sms(): void
    {
        $unverified = User::factory()->unverified()->create(['role' => 'reader', 'is_active' => true]);
        $send = '/api/creator-applications/phone/send-code';
        $this->actingAs($unverified)->postJson($send, ['phone' => '0912345678'])
            ->assertStatus(422)->assertJsonPath('error_code', 'EMAIL_NOT_VERIFIED');

        config(['phone_otp.driver' => 'none']);
        $this->actingAs($this->reader)->postJson($send, ['phone' => '0912345678'])
            ->assertStatus(503)->assertJsonMissingPath('demo_code');
    }

    public function test_commitment_is_recorded_and_phone_is_encrypted_and_admin_only(): void
    {
        app(PhoneVerificationService::class)->markVerified($this->reader, '0912345678');
        $id = $this->actingAs($this->reader)->postJson('/api/creator-applications', $this->payload())
            ->assertStatus(201)->assertJsonMissingPath('data.phone')->json('data.id');

        $application = CreatorApplication::findOrFail($id);
        $this->assertSame('0912345678', $application->phone);
        $this->assertNotNull($application->commitment_accepted_at);
        $this->assertSame(config('legal.creator_policy_version'), $application->commitment_version);
        $this->assertStringNotContainsString('0912345678', DB::table('creator_applications')->value('phone'));
        $this->getJson('/api/creator-applications/my')->assertOk()->assertDontSee('0912345678');

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin)->getJson("/api/admin/creator-applications/{$id}")->assertOk()->assertJsonPath('data.phone', '0912345678');
    }
}
