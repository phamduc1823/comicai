<?php

namespace Tests\Feature;

use App\Models\CreatorBankAccount;
use App\Models\CreatorWithdrawalRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Policies\CreatorWithdrawalRequestPolicy;
use App\Services\Contracts\CreatorWithdrawalServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SecurityP0BugFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['coin.rate' => 1000]);
        config(['coin.withdrawal.min_vnd' => 50000]);
    }

    protected function createUser(string $role = 'creator', bool $isActive = true): User
    {
        static $counter = 1;
        $counter++;

        $user = new User([
            'name' => ucfirst($role) . " SecP0 {$counter}",
            'email' => "secp0_{$role}_{$counter}_" . uniqid() . '@test.com',
            'password' => bcrypt('password123'),
        ]);
        $user->role = $role;
        $user->is_active = $isActive;
        $user->save();

        return $user;
    }

    protected function createWallet(User $user, int $balance = 500, int $withdrawable = 500): Wallet
    {
        return Wallet::create([
            'user_id' => $user->id,
            'balance' => $balance,
            'withdrawable_balance' => $withdrawable,
            'debt_balance' => 0,
            'needs_withdrawal_reconciliation' => false,
        ]);
    }

    protected function seedCreatorWithdrawal(User $creator, int $amountVnd = 100000): array
    {
        $bankRes = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/bank-accounts', [
            'bank_name' => 'Vietcombank',
            'bank_code' => '970436',
            'account_holder_name' => 'NGUYEN VAN CREATOR',
            'account_number' => '001122334455',
            'branch' => 'Ha Noi',
            'is_default' => true,
        ]);
        $bankRes->assertStatus(201);
        $bankId = (int) $bankRes->json('data.id');

        $wrRes = $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => $amountVnd,
            'bank_account_id' => $bankId,
            'note' => 'Security verification withdrawal',
        ]);
        $wrRes->assertStatus(201);

        return [
            'bank_id' => $bankId,
            'withdrawal_id' => (int) $wrRes->json('data.id'),
            'withdrawal' => CreatorWithdrawalRequest::findOrFail((int) $wrRes->json('data.id')),
        ];
    }

    public function test_bug_r1_001_creator_withdrawal_api_blocks_admin_guest_reader_and_allows_creator(): void
    {
        $reader = $this->createUser('reader');
        $creator = $this->createUser('creator');
        $admin = $this->createUser('admin');

        $this->createWallet($creator, 500, 500);
        $this->createWallet($admin, 500, 500);

        // 1. Guest -> HTTP 401 (tested before any actingAs session is bound)
        $guestEndpoints = [
            ['GET', '/api/creator/bank-accounts'],
            ['POST', '/api/creator/bank-accounts', ['bank_name' => 'ACB']],
            ['GET', '/api/creator/bank-accounts/1'],
            ['PUT', '/api/creator/bank-accounts/1', ['bank_name' => 'ACB']],
            ['PUT', '/api/creator/bank-accounts/1/default'],
            ['DELETE', '/api/creator/bank-accounts/1'],
            ['GET', '/api/creator/bank-accounts/1/qr'],
            ['GET', '/api/creator/withdrawals/balance'],
            ['GET', '/api/creator/withdrawals'],
            ['POST', '/api/creator/withdrawals', ['amount_vnd' => 50000, 'bank_account_id' => 1]],
            ['GET', '/api/creator/withdrawals/1'],
            ['POST', '/api/creator/withdrawals/1/cancel'],
            ['GET', '/api/creator/withdrawals/1/qr'],
        ];
        foreach ($guestEndpoints as $ep) {
            [$method, $uri] = $ep;
            $payload = $ep[2] ?? [];
            $this->json($method, $uri, $payload)
                ->assertStatus(401)
                ->assertJson(['message' => 'Unauthenticated.']);
        }

        $seeded = $this->seedCreatorWithdrawal($creator, 100000);
        $bankId = $seeded['bank_id'];
        $wrId = $seeded['withdrawal_id'];

        $endpoints = [
            ['GET', '/api/creator/bank-accounts'],
            ['POST', '/api/creator/bank-accounts', [
                'bank_name' => 'ACB',
                'account_holder_name' => 'ADMIN TEST',
                'account_number' => '9988776655',
            ]],
            ['GET', "/api/creator/bank-accounts/{$bankId}"],
            ['PUT', "/api/creator/bank-accounts/{$bankId}", ['bank_name' => 'ACB']],
            ['PUT', "/api/creator/bank-accounts/{$bankId}/default"],
            ['DELETE', "/api/creator/bank-accounts/{$bankId}"],
            ['GET', "/api/creator/bank-accounts/{$bankId}/qr"],
            ['GET', '/api/creator/withdrawals/balance'],
            ['GET', '/api/creator/withdrawals'],
            ['POST', '/api/creator/withdrawals', [
                'amount_vnd' => 50000,
                'bank_account_id' => $bankId,
            ]],
            ['GET', "/api/creator/withdrawals/{$wrId}"],
            ['POST', "/api/creator/withdrawals/{$wrId}/cancel"],
            ['GET', "/api/creator/withdrawals/{$wrId}/qr"],
        ];

        // 2. Reader -> HTTP 403
        foreach ($endpoints as $ep) {
            [$method, $uri] = $ep;
            $payload = $ep[2] ?? [];
            $this->actingAs($reader, 'sanctum')
                ->json($method, $uri, $payload)
                ->assertStatus(403)
                ->assertJson([
                    'status' => 'error',
                    'message' => 'Bạn không có quyền thực hiện hành động này.',
                ]);
        }

        // 3. Admin -> HTTP 403 across ALL 13 Creator Bank Account & Withdrawal endpoints
        foreach ($endpoints as $ep) {
            [$method, $uri] = $ep;
            $payload = $ep[2] ?? [];
            $this->actingAs($admin, 'sanctum')
                ->json($method, $uri, $payload)
                ->assertStatus(403)
                ->assertJson([
                    'status' => 'error',
                    'message' => 'Bạn không có quyền thực hiện hành động này.',
                ]);
        }

        // 4. Service-layer defense-in-depth also blocks Admin
        try {
            app(CreatorWithdrawalServiceInterface::class)->getWithdrawableBalance($admin);
            $this->fail('Expected CreatorWithdrawalService::ensureActiveCreator to reject admin.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // 5. Creator regression: valid creator still uses Creator Withdrawal API normally
        $this->actingAs($creator, 'sanctum')
            ->getJson('/api/creator/withdrawals/balance')
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->actingAs($creator, 'sanctum')
            ->getJson("/api/creator/withdrawals/{$wrId}")
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        // 6. Admin regression: Admin Hub & non-withdrawal Creator Studio routes remain intact
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/withdrawals')->assertStatus(200);
        $this->actingAs($admin, 'sanctum')->getJson('/api/creator/comics')->assertStatus(200);
        $this->actingAs($admin, 'sanctum')->getJson('/api/creator/earnings/summary')->assertStatus(200);
        $this->actingAs($admin, 'sanctum')->postJson('/api/tags', ['name' => 'Admin Tag SecTest'])->assertStatus(201);
    }

    public function test_bug_r1_002_admin_cannot_self_manage_own_withdrawal_but_can_manage_other_creators(): void
    {
        $adminA = $this->createUser('creator'); // temporarily creator to create legitimate withdrawal
        $creatorB = $this->createUser('creator');
        $creatorC = $this->createUser('creator');
        $reader = $this->createUser('reader');
        $inactiveAdmin = $this->createUser('admin', false);

        $this->createWallet($adminA, 500, 500);
        $this->createWallet($creatorB, 500, 500);
        $this->createWallet($creatorC, 500, 500);

        $ownSeed = $this->seedCreatorWithdrawal($adminA, 100000);
        $bSeed = $this->seedCreatorWithdrawal($creatorB, 100000);
        $cSeed = $this->seedCreatorWithdrawal($creatorC, 100000);

        // Promote account A to Admin (so Admin A owns a pending withdrawal)
        $adminA->role = 'admin';
        $adminA->save();
        $adminA->refresh();

        $ownWr = $ownSeed['withdrawal']->fresh();
        $bWr = $bSeed['withdrawal']->fresh();
        $cWr = $cSeed['withdrawal']->fresh();

        $policy = new CreatorWithdrawalRequestPolicy();

        // Policy matrix assertions
        $this->assertFalse($policy->manage($adminA, $ownWr));
        $this->assertTrue($policy->manage($adminA, $bWr));
        $this->assertTrue($policy->manage($adminA, $cWr));
        $this->assertFalse($policy->manage($creatorB, $bWr));
        $this->assertTrue($policy->view($creatorB, $bWr));
        $this->assertFalse($policy->revealBankAccount($creatorB, $bWr));
        $this->assertFalse($policy->manage($reader, $bWr));
        $this->assertFalse($policy->manage($inactiveAdmin, $bWr));

        // Admin detail shows can_manage=false for Admin A's own withdrawal
        $this->actingAs($adminA, 'sanctum')
            ->getJson("/api/admin/withdrawals/{$ownWr->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.permissions.can_manage', false);

        // Admin A blocked (403) on start-processing & reject; spoofed user_id payload is also prohibited (422 anti-IDOR)
        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$ownWr->id}/start-processing")
            ->assertStatus(403);

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$ownWr->id}/start-processing", ['user_id' => $creatorB->id])
            ->assertStatus(422);

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$ownWr->id}/reject", [
                'reason' => 'Self reject attempt',
            ])
            ->assertStatus(403);

        // Even if own withdrawal were in processing state, confirm-paid & mark-failed are blocked (403)
        $ownWr->status = CreatorWithdrawalRequest::STATUS_PROCESSING;
        $ownWr->save();

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$ownWr->id}/confirm-paid", [
                'bank_transaction_reference' => 'SELF-TX-001',
            ])
            ->assertStatus(403);

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$ownWr->id}/confirm-paid", [
                'bank_transaction_reference' => 'SELF-TX-001',
                'user_id' => $creatorB->id,
            ])
            ->assertStatus(422);

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$ownWr->id}/mark-failed", [
                'reason' => 'Self mark-failed attempt',
            ])
            ->assertStatus(403);

        $this->assertSame(CreatorWithdrawalRequest::STATUS_PROCESSING, $ownWr->fresh()->status);

        // Unauthorized users blocked on Admin Withdrawal API for Creator B's withdrawal
        $this->actingAs($reader, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$bWr->id}/start-processing")
            ->assertStatus(403);
        $this->actingAs($creatorB, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$bWr->id}/start-processing")
            ->assertStatus(403);
        $this->actingAs($inactiveAdmin, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$bWr->id}/start-processing")
            ->assertStatus(403);

        // Admin A CAN manage Creator B and Creator C withdrawals normally
        $this->actingAs($adminA, 'sanctum')
            ->getJson("/api/admin/withdrawals/{$bWr->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.permissions.can_manage', true);

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$bWr->id}/start-processing")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'processing');

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$bWr->id}/confirm-paid", [
                'bank_transaction_reference' => 'BANK-TX-CREATOR-B',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'paid');

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/withdrawals/{$cWr->id}/reject", [
                'reason' => 'Valid rejection of Creator C request',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected');
    }
}
