<?php

namespace Tests\Feature;

use App\Exceptions\IdempotencyPayloadMismatchException;
use App\Exceptions\InsufficientCoinsException;
use App\Models\CoinTransaction;
use App\Models\CreatorWithdrawableLedger;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AI\Contracts\AiCoinBillingServiceInterface;
use App\Services\AI\Exceptions\AiBillingNotConfiguredException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiCoinBillingServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_billing_throws_when_coin_price_not_approved_and_leaves_wallet_untouched(): void
    {
        $user = User::factory()->create(['role' => 'reader']);
        $wallet = Wallet::create([
            'user_id' => $user->id,
            'balance' => 100,
            'withdrawable_balance' => 0,
        ]);

        \Illuminate\Support\Facades\Config::set('ai.billing.coin_prices.search', null);
        $billing = app(AiCoinBillingServiceInterface::class);
        $this->assertNull($billing->getApprovedPrice('search'));
        $this->assertFalse($billing->hasSufficientCoins($user, 'search'));

        try {
            $billing->charge($user, 'search', 'ai_key_unconfigured_1', ['price' => 0]);
            $this->fail('Expected AiBillingNotConfiguredException');
        } catch (AiBillingNotConfiguredException $e) {
            $this->assertSame('AI_BILLING_NOT_CONFIGURED', $e->errorCode);
        }

        $wallet->refresh();
        $this->assertSame(100, (int) $wallet->balance);
        $this->assertDatabaseCount('coin_transactions', 0);
    }

    public function test_charge_ignores_client_price_enforces_waterfall_idempotency_and_refunds_safely(): void
    {
        $user = User::factory()->create(['role' => 'creator']);
        // 5 non-withdrawable + 15 withdrawable = 20 total
        $wallet = Wallet::create([
            'user_id' => $user->id,
            'balance' => 20,
            'withdrawable_balance' => 15,
        ]);

        // Simulate explicitly approved server-side price in SystemSetting for test only
        SystemSetting::set('ai.billing.coin_prices.search', 10, 'integer');

        $billing = app(AiCoinBillingServiceInterface::class);
        $this->assertSame(10, $billing->getApprovedPrice('search'));
        $this->assertTrue($billing->hasSufficientCoins($user, 'search'));

        // Client attempts to spoof price=0 and coin_cost=1 -> backend charges server price 10
        $charge = $billing->charge($user, 'search', 'search_req_001', [
            'price' => 0,
            'coin_cost' => 1,
            'prompt_id' => 'p_1',
        ]);

        $this->assertSame('charged', $charge['status']);
        $this->assertSame(10, $charge['amount_debited']);
        $this->assertSame(10, $charge['remaining_balance']);

        $wallet->refresh();
        // Waterfall: 5 non-withdrawable spent first + 5 from withdrawable -> 10 withdrawable remaining
        $this->assertSame(10, (int) $wallet->balance);
        $this->assertSame(10, (int) $wallet->withdrawable_balance);

        // Replay with identical idempotency key -> no double charging
        $replay = $billing->charge($user, 'search', 'search_req_001', [
            'price' => 999, // ignored client field
            'prompt_id' => 'p_1',
        ]);
        $this->assertSame('replayed', $replay['status']);
        $this->assertSame($charge['transaction_id'], $replay['transaction_id']);
        $this->assertSame(10, (int) $wallet->fresh()->balance);

        // Different payload with same idempotency key -> rejected
        try {
            $billing->charge($user, 'search', 'search_req_001', ['prompt_id' => 'p_2']);
            $this->fail('Expected IdempotencyPayloadMismatchException');
        } catch (IdempotencyPayloadMismatchException) {
            $this->assertTrue(true);
        }

        // Refund on AI failure -> restores balance & withdrawable_balance idempotently
        $debitTx = CoinTransaction::findOrFail($charge['transaction_id']);
        $refund1 = $billing->refundOnFailure($user, $debitTx, 'Upstream 503', 'refund_search_req_001');
        $refund2 = $billing->refundOnFailure($user, $debitTx, 'Upstream 503', 'refund_search_req_001');

        $this->assertSame($refund1->id, $refund2->id);
        $wallet->refresh();
        $this->assertSame(20, (int) $wallet->balance);
        $this->assertSame(15, (int) $wallet->withdrawable_balance);

        $this->assertDatabaseHas('creator_withdrawable_ledgers', [
            'wallet_id' => $wallet->id,
            'type' => CreatorWithdrawableLedger::TYPE_SPENDING_DEBIT,
            'amount' => 5,
        ]);
        $this->assertDatabaseHas('creator_withdrawable_ledgers', [
            'wallet_id' => $wallet->id,
            'type' => CreatorWithdrawableLedger::TYPE_REFUND_RESTORE,
            'amount' => 5,
        ]);

        // Insufficient balance when price exceeds wallet
        SystemSetting::set('ai.billing.coin_prices.search', 50, 'integer');
        $this->expectException(InsufficientCoinsException::class);
        $billing->charge($user, 'search', 'search_req_002', ['prompt_id' => 'p_3']);
    }
}
