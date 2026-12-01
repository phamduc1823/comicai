<?php

namespace Tests\Feature;

use App\Models\CoinTransaction;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WelcomeBonusAndCoinTopUpTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $reader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin Boss',
            'email' => 'admin@bluetoon.com',
            'password' => 'secret123',
        ]);
        $this->admin->role = 'admin';
        $this->admin->is_active = true;
        $this->admin->save();

        $this->reader = User::create([
            'name' => 'Regular Reader',
            'email' => 'reader@bluetoon.com',
            'password' => 'secret123',
        ]);
        $this->reader->role = 'reader';
        $this->reader->is_active = true;
        $this->reader->save();
    }

    public function test_default_welcome_bonus_is_50_coins_on_registration(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Độc Giả 50',
            'email' => 'reader50@bluetoon.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertStatus(201);

        $user = User::where('email', 'reader50@bluetoon.com')->firstOrFail();
        $wallet = Wallet::where('user_id', $user->id)->firstOrFail();

        $this->assertEquals(50, $wallet->balance);

        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'type' => 'welcome_bonus',
            'amount' => 50,
            'balance_before' => 0,
            'balance_after' => 50,
            'description' => 'Tặng 50 Coin chào mừng thành viên mới',
            'idempotency_key' => 'welcome_' . $user->id,
        ]);
    }

    public function test_admin_can_retrieve_welcome_bonus_configuration(): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/settings/welcome-bonus');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'enabled' => true,
                    'amount' => 50,
                ],
            ]);
    }

    public function test_admin_can_update_welcome_bonus_to_100_coins(): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/settings/welcome-bonus', [
                'enabled' => true,
                'amount' => 100,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'message' => 'Cập nhật cấu hình thưởng chào mừng thành công.',
                'data' => [
                    'enabled' => true,
                    'amount' => 100,
                ],
            ]);

        $this->assertEquals('1', SystemSetting::get('welcome_bonus_enabled'));
        $this->assertEquals(100, SystemSetting::get('welcome_bonus_amount'));
    }

    public function test_subsequent_registration_receives_updated_100_coins(): void
    {
        // Update setting to 100
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/settings/welcome-bonus', [
                'enabled' => true,
                'amount' => 100,
            ])
            ->assertStatus(200);

        // Register new user
        $response = $this->postJson('/api/register', [
            'name' => 'Độc Giả 100',
            'email' => 'reader100@bluetoon.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertStatus(201);

        $user = User::where('email', 'reader100@bluetoon.com')->firstOrFail();
        $wallet = Wallet::where('user_id', $user->id)->firstOrFail();

        $this->assertEquals(100, $wallet->balance);

        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $user->id,
            'type' => 'welcome_bonus',
            'amount' => 100,
            'description' => 'Tặng 100 Coin chào mừng thành viên mới',
        ]);
    }

    public function test_admin_can_turn_off_welcome_bonus(): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/settings/welcome-bonus', [
                'enabled' => false,
                'amount' => 50,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.enabled', false);

        // When turned off, newly registered user receives 0 Coin and no welcome_bonus transaction
        $regResponse = $this->postJson('/api/register', [
            'name' => 'Độc Giả Không Thưởng',
            'email' => 'reader_zero@bluetoon.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $regResponse->assertStatus(201);

        $user = User::where('email', 'reader_zero@bluetoon.com')->firstOrFail();
        $wallet = Wallet::where('user_id', $user->id)->firstOrFail();

        $this->assertEquals(0, $wallet->balance);

        $this->assertDatabaseMissing('coin_transactions', [
            'user_id' => $user->id,
            'type' => 'welcome_bonus',
        ]);
    }

    public function test_welcome_bonus_config_validation_rejects_invalid_values(): void
    {
        // 0 coin
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/settings/welcome-bonus', [
                'enabled' => true,
                'amount' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        // Negative coin
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/settings/welcome-bonus', [
                'enabled' => true,
                'amount' => -10,
            ])
            ->assertStatus(422);

        // Exceeds upper limit 1000
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/settings/welcome-bonus', [
                'enabled' => true,
                'amount' => 1001,
            ])
            ->assertStatus(422);

        // Missing enabled
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/settings/welcome-bonus', [
                'amount' => 50,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['enabled']);
    }

    public function test_non_admin_cannot_update_welcome_bonus_config(): void
    {
        $response = $this->actingAs($this->reader, 'sanctum')
            ->putJson('/api/admin/settings/welcome-bonus', [
                'enabled' => true,
                'amount' => 500,
            ]);

        $response->assertStatus(403);
    }

    public function test_faucet_endpoint_is_discontinued_and_returns_410(): void
    {
        $response = $this->actingAs($this->reader, 'sanctum')
            ->postJson('/api/wallet/faucet');

        $response->assertStatus(410)
            ->assertJson([
                'status' => 'error',
                'error_code' => 'FAUCET_DISCONTINUED',
            ]);
    }

    public function test_packages_endpoint_returns_six_standard_packages_with_bank_transfer(): void
    {
        $response = $this->actingAs($this->reader, 'sanctum')
            ->getJson('/api/wallet/packages');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'rate' => 1000,
                    'currency' => 'VND',
                    'payment_method' => 'bank_transfer_qr',
                ],
            ]);

        $packages = $response->json('data.packages');
        $this->assertCount(6, $packages);

        // Verify package details
        $this->assertEquals(10, $packages[0]['coins']);
        $this->assertEquals(10000, $packages[0]['final_price']);
        $this->assertEquals(0, $packages[0]['discount_percent']);

        $this->assertEquals(20, $packages[1]['coins']);
        $this->assertEquals(20000, $packages[1]['final_price']);

        $this->assertEquals(50, $packages[2]['coins']);
        $this->assertEquals(50000, $packages[2]['final_price']);

        $this->assertEquals(100, $packages[3]['coins']);
        $this->assertEquals(95000, $packages[3]['final_price']);
        $this->assertEquals(5, $packages[3]['discount_percent']);

        $this->assertEquals(200, $packages[4]['coins']);
        $this->assertEquals(190000, $packages[4]['final_price']);
        $this->assertEquals(5, $packages[4]['discount_percent']);

        $this->assertEquals(500, $packages[5]['coins']);
        $this->assertEquals(450000, $packages[5]['final_price']);
        $this->assertEquals(10, $packages[5]['discount_percent']);
    }

    public function test_wallet_show_returns_packages_and_exchange_rate(): void
    {
        $response = $this->actingAs($this->reader, 'sanctum')
            ->getJson('/api/wallet');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'user_id' => $this->reader->id,
                    'balance' => 50,
                    'currency' => 'COIN',
                    'exchange_rate' => 1000,
                    'payment_method' => 'bank_transfer_qr',
                ],
            ]);

        $this->assertCount(6, $response->json('data.packages'));
    }

    public function test_existing_welcome_bonus_transactions_are_never_revoked_or_overwritten(): void
    {
        // Give reader an existing welcome bonus of 100 coins created previously
        $wallet = app(WalletServiceInterface::class)->getOrCreateWallet($this->reader);
        $this->assertEquals(50, $wallet->balance);

        // Admin changes config to 20
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/settings/welcome-bonus', [
                'enabled' => true,
                'amount' => 20,
            ])
            ->assertStatus(200);

        // Fetching wallet again does not change reader's existing balance or add another transaction
        $walletAgain = app(WalletServiceInterface::class)->getOrCreateWallet($this->reader);
        $this->assertEquals(50, $walletAgain->balance);

        $txCount = CoinTransaction::where('user_id', $this->reader->id)
            ->where('type', 'welcome_bonus')
            ->count();
        $this->assertEquals(1, $txCount);
    }
}
