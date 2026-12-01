<?php

namespace Tests\Feature;

use App\Events\NotificationCreated;
use App\Events\WithdrawalCancelled;
use App\Events\WithdrawalCreated;
use App\Events\WithdrawalFailed;
use App\Events\WithdrawalPaid;
use App\Events\WithdrawalProcessing;
use App\Events\WithdrawalRejected;
use App\Models\CreatorWithdrawalRequest;
use App\Models\CreatorWithdrawalStatusHistory;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\CreatorWithdrawalStatusNotification;
use App\Notifications\CreatorWithdrawalSubmittedNotification;
use App\Services\Contracts\CreatorWithdrawalServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WithdrawalRealtimeNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['coin.rate' => 1000]);
        config(['coin.withdrawal.min_vnd' => 50000]);

        // Configure Reverb broadcaster connection for test channel authorization signing
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb' => [
                'driver' => 'reverb',
                'key' => 'test-reverb-key',
                'secret' => 'test-reverb-secret',
                'app_id' => '100001',
                'options' => [
                    'host' => 'localhost',
                    'port' => 8080,
                    'scheme' => 'http',
                    'useTLS' => false,
                ],
            ],
        ]);

        require base_path('routes/channels.php');
    }

    protected function createUser(string $role = 'creator', bool $isActive = true): User
    {
        return User::factory()->create([
            'role' => $role,
            'is_active' => $isActive,
            'email_verified_at' => now(),
        ]);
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

    protected function createBankAccount(User $creator, string $accountNumber = '0011009998888'): int
    {
        $res = $this->actingAs($creator, 'sanctum')->post('/api/creator/bank-accounts', [
            'bank_name' => 'Vietcombank',
            'bank_code' => 'VCB',
            'account_holder_name' => 'NGUYEN VAN CREATOR',
            'account_number' => $accountNumber,
            'branch' => 'Ha Noi',
            'is_default' => true,
            'qr_image' => UploadedFile::fake()->image('qr.png', 200, 200),
        ]);
        $res->assertStatus(201);

        return (int) $res->json('data.id');
    }

    public function test_broadcast_channel_authorization_for_creator_and_admin_withdrawal_channels(): void
    {
        $creator1 = $this->createUser('creator', isActive: true);
        $creator2 = $this->createUser('creator', isActive: true);
        $reader = $this->createUser('reader', isActive: true);
        $activeAdmin = $this->createUser('admin', isActive: true);
        $inactiveAdmin = $this->createUser('admin', isActive: false);
        $inactiveCreator = $this->createUser('creator', isActive: false);

        // Guest rejected 401
        $this->postJson('/api/broadcasting/auth', [
            'channel_name' => "private-users.{$creator1->id}",
            'socket_id' => '1234.5678',
        ])->assertUnauthorized();

        $this->postJson('/api/broadcasting/auth', [
            'channel_name' => 'private-admin.withdrawals',
            'socket_id' => '1234.5678',
        ])->assertUnauthorized();

        // Creator can subscribe to own private-users.{id} channel
        $this->actingAs($creator1, 'sanctum')->postJson('/api/broadcasting/auth', [
            'channel_name' => "private-users.{$creator1->id}",
            'socket_id' => '1234.5678',
        ])->assertOk()->assertJsonStructure(['auth']);

        // Creator cannot subscribe to another creator's private-users.{id} channel
        $this->actingAs($creator1, 'sanctum')->postJson('/api/broadcasting/auth', [
            'channel_name' => "private-users.{$creator2->id}",
            'socket_id' => '1234.5678',
        ])->assertForbidden();

        // Inactive creator cannot subscribe even to own channel
        $this->actingAs($inactiveCreator, 'sanctum')->postJson('/api/broadcasting/auth', [
            'channel_name' => "private-users.{$inactiveCreator->id}",
            'socket_id' => '1234.5678',
        ])->assertForbidden();

        // Reader and Creator cannot subscribe to private-admin.withdrawals
        $this->actingAs($reader, 'sanctum')->postJson('/api/broadcasting/auth', [
            'channel_name' => 'private-admin.withdrawals',
            'socket_id' => '1234.5678',
        ])->assertForbidden();

        $this->actingAs($creator1, 'sanctum')->postJson('/api/broadcasting/auth', [
            'channel_name' => 'private-admin.withdrawals',
            'socket_id' => '1234.5678',
        ])->assertForbidden();

        // Active Admin can subscribe to private-admin.withdrawals
        $this->actingAs($activeAdmin, 'sanctum')->postJson('/api/broadcasting/auth', [
            'channel_name' => 'private-admin.withdrawals',
            'socket_id' => '1234.5678',
        ])->assertOk()->assertJsonStructure(['auth']);

        // Inactive Admin is rejected from both channels
        $this->actingAs($inactiveAdmin, 'sanctum')->postJson('/api/broadcasting/auth', [
            'channel_name' => 'private-admin.withdrawals',
            'socket_id' => '1234.5678',
        ])->assertForbidden();

        $this->actingAs($inactiveAdmin, 'sanctum')->postJson('/api/broadcasting/auth', [
            'channel_name' => "private-users.{$inactiveAdmin->id}",
            'socket_id' => '1234.5678',
        ])->assertForbidden();
    }

    public function test_lifecycle_events_notifications_channels_and_payload_security(): void
    {
        Event::fake([
            WithdrawalCreated::class,
            WithdrawalCancelled::class,
            WithdrawalProcessing::class,
            WithdrawalRejected::class,
            WithdrawalPaid::class,
            WithdrawalFailed::class,
            NotificationCreated::class,
        ]);

        $activeAdmin = $this->createUser('admin', isActive: true);
        $inactiveAdmin = $this->createUser('admin', isActive: false);
        $creator = $this->createUser('creator', isActive: true);
        $this->createWallet($creator, 500, 500);
        $plaintextAccount = '0011009998888';
        $bankId = $this->createBankAccount($creator, $plaintextAccount);

        // 1. Create withdrawal -> withdrawal.created
        $createRes = $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'idem-create-1')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 100000,
                'bank_account_id' => $bankId,
            ]);
        $createRes->assertStatus(201);
        $wr1Id = (int) $createRes->json('data.id');
        $wr1 = CreatorWithdrawalRequest::findOrFail($wr1Id);

        Event::assertDispatched(WithdrawalCreated::class, function (WithdrawalCreated $e) use ($wr1, $creator) {
            $channels = array_map(fn ($ch) => $ch->name, $e->broadcastOn());
            $payload = $e->broadcastWith();

            return $e->broadcastAs() === 'withdrawal.created'
                && in_array("private-users.{$creator->id}", $channels, true)
                && in_array('private-admin.withdrawals', $channels, true)
                && $payload['withdrawal_id'] === $wr1->id
                && $payload['withdrawal_code'] === $wr1->withdrawal_code
                && $payload['creator_id'] === $creator->id
                && $payload['amount_vnd'] === 100000
                && $payload['amount_coin'] === 100
                && $payload['status'] === 'pending';
        });

        // Idempotent retry on create must NOT emit a second event or duplicate notification
        $this->actingAs($creator, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'idem-create-1')
            ->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 100000,
                'bank_account_id' => $bankId,
            ])
            ->assertStatus(201);

        Event::assertDispatchedTimes(WithdrawalCreated::class, 1);
        $this->assertSame(1, $activeAdmin->notifications()->where('type', CreatorWithdrawalSubmittedNotification::class)->count());
        $this->assertSame(0, $inactiveAdmin->notifications()->count());

        // 2. Start processing -> withdrawal.processing
        $this->flushHeaders();
        $this->actingAs($activeAdmin, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'idem-proc-1')
            ->postJson("/api/admin/withdrawals/{$wr1Id}/start-processing")
            ->assertStatus(200);

        // Retry with same key -> no duplicate event
        $this->actingAs($activeAdmin, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'idem-proc-1')
            ->postJson("/api/admin/withdrawals/{$wr1Id}/start-processing")
            ->assertStatus(200);

        Event::assertDispatchedTimes(WithdrawalProcessing::class, 1);
        Event::assertDispatched(WithdrawalProcessing::class, fn (WithdrawalProcessing $e) => $e->broadcastAs() === 'withdrawal.processing' && $e->status === 'processing');

        // 3. Confirm paid -> withdrawal.paid
        $this->flushHeaders();
        $this->actingAs($activeAdmin, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'idem-paid-1')
            ->postJson("/api/admin/withdrawals/{$wr1Id}/confirm-paid", [
                'bank_transaction_reference' => 'VCB-RT-001',
            ])
            ->assertStatus(200);

        $this->actingAs($activeAdmin, 'sanctum')
            ->withHeader('X-Idempotency-Key', 'idem-paid-1')
            ->postJson("/api/admin/withdrawals/{$wr1Id}/confirm-paid", [
                'bank_transaction_reference' => 'VCB-RT-001',
            ])
            ->assertStatus(200);

        Event::assertDispatchedTimes(WithdrawalPaid::class, 1);
        Event::assertDispatched(WithdrawalPaid::class, fn (WithdrawalPaid $e) => $e->broadcastAs() === 'withdrawal.paid' && $e->status === 'paid');

        // 4. Create second withdrawal then cancel -> withdrawal.cancelled
        $this->flushHeaders();
        $wr2Id = (int) $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 50000,
            'bank_account_id' => $bankId,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($creator, 'sanctum')->postJson("/api/creator/withdrawals/{$wr2Id}/cancel")->assertStatus(200);
        // Invalid repeat cancel -> no duplicate event
        $this->actingAs($creator, 'sanctum')->postJson("/api/creator/withdrawals/{$wr2Id}/cancel")->assertStatus(422);

        Event::assertDispatchedTimes(WithdrawalCancelled::class, 1);
        Event::assertDispatched(WithdrawalCancelled::class, fn (WithdrawalCancelled $e) => $e->broadcastAs() === 'withdrawal.cancelled' && $e->status === 'cancelled');

        // 5. Create third withdrawal then reject -> withdrawal.rejected
        $wr3Id = (int) $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 50000,
            'bank_account_id' => $bankId,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($activeAdmin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr3Id}/reject", [
            'reason' => 'Sai ten chu tai khoan ngan hang',
        ])->assertStatus(200);

        Event::assertDispatchedTimes(WithdrawalRejected::class, 1);
        Event::assertDispatched(WithdrawalRejected::class, fn (WithdrawalRejected $e) => $e->broadcastAs() === 'withdrawal.rejected' && $e->status === 'rejected');

        // 6. Create fourth withdrawal -> startProcessing -> markFailed -> withdrawal.failed
        $wr4Id = (int) $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 50000,
            'bank_account_id' => $bankId,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($activeAdmin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr4Id}/start-processing")->assertStatus(200);
        $this->actingAs($activeAdmin, 'sanctum')->postJson("/api/admin/withdrawals/{$wr4Id}/mark-failed", [
            'reason' => 'Ngan hang thu huong tra ve ma loi',
            'bank_error_code' => 'ERR_ACC',
            'metadata' => [
                'bank_channel' => 'NAPAS247',
                'bank_reference' => 'SECRET-INTERNAL-REF',
            ],
        ])->assertStatus(200);

        Event::assertDispatchedTimes(WithdrawalFailed::class, 1);
        Event::assertDispatched(WithdrawalFailed::class, function (WithdrawalFailed $e) use ($wr4Id, $plaintextAccount) {
            $json = json_encode($e->broadcastWith());

            return $e->broadcastAs() === 'withdrawal.failed'
                && $e->withdrawalId === $wr4Id
                && $e->status === 'failed'
                && ! str_contains($json, $plaintextAccount)
                && ! str_contains($json, 'qr_image_path')
                && ! str_contains($json, 'creator_withdrawal_qr')
                && ! str_contains($json, 'account_number')
                && ! str_contains($json, 'SECRET-INTERNAL-REF');
        });

        // Verify payload security across ALL persisted DatabaseNotifications
        $allNotifications = DatabaseNotification::all();
        $this->assertGreaterThanOrEqual(8, $allNotifications->count());
        foreach ($allNotifications as $notif) {
            $encoded = json_encode($notif->data, JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString($plaintextAccount, $encoded);
            $this->assertStringNotContainsString('******8888', $encoded);
            $this->assertStringNotContainsString('creator_bank_qr', $encoded);
            $this->assertStringNotContainsString('creator_withdrawal_qr', $encoded);
            $this->assertStringNotContainsString('account_number_encrypted', $encoded);
            $this->assertStringNotContainsString('SECRET-INTERNAL-REF', $encoded);
            if ($notif->type === CreatorWithdrawalStatusNotification::class) {
                $this->assertStringNotContainsString($activeAdmin->name, $encoded);
            }
        }

        // Creator Notification API returns withdrawal notifications via Notification Bell integration
        $creatorNotifsRes = $this->actingAs($creator, 'sanctum')->getJson('/api/notifications');
        $creatorNotifsRes->assertStatus(200);
        $kinds = collect($creatorNotifsRes->json('data'))->pluck('type')->all();
        $this->assertContains('withdrawal_processing', $kinds);
        $this->assertContains('withdrawal_paid', $kinds);
        $this->assertContains('withdrawal_rejected', $kinds);
        $this->assertContains('withdrawal_failed', $kinds);
    }

    public function test_transaction_rollback_does_not_broadcast_or_create_notification(): void
    {
        Event::fake([
            WithdrawalCreated::class,
            WithdrawalCancelled::class,
            WithdrawalProcessing::class,
            WithdrawalRejected::class,
            WithdrawalPaid::class,
            WithdrawalFailed::class,
            NotificationCreated::class,
        ]);

        $admin = $this->createUser('admin', isActive: true);
        $creator = $this->createUser('creator', isActive: true);
        $this->createWallet($creator, 200, 200);
        $bankId = $this->createBankAccount($creator);

        // 1. Force failure during withdrawal creation before commit
        $throwOnCreate = true;
        CreatorWithdrawalStatusHistory::creating(function () use (&$throwOnCreate) {
            if ($throwOnCreate) {
                throw new \RuntimeException('Simulated failure before commit on create');
            }
        });
        try {
            $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
                'amount_vnd' => 100000,
                'bank_account_id' => $bankId,
            ])->assertStatus(500);
        } finally {
            $throwOnCreate = false;
        }

        Event::assertNotDispatched(WithdrawalCreated::class);
        Event::assertNotDispatched(NotificationCreated::class);
        $this->assertSame(0, DatabaseNotification::count());

        // 2. Create valid withdrawal, reset Event fake, then force rollback during reject
        $wrId = (int) $this->actingAs($creator, 'sanctum')->postJson('/api/creator/withdrawals', [
            'amount_vnd' => 100000,
            'bank_account_id' => $bankId,
        ])->assertStatus(201)->json('data.id');

        Event::assertDispatchedTimes(WithdrawalCreated::class, 1);

        $throwOnReject = true;
        CreatorWithdrawalStatusHistory::creating(function () use (&$throwOnReject) {
            if ($throwOnReject) {
                throw new \RuntimeException('Simulated failure before commit on reject');
            }
        });
        try {
            $this->actingAs($admin, 'sanctum')->postJson("/api/admin/withdrawals/{$wrId}/reject", [
                'reason' => 'Should roll back completely',
            ])->assertStatus(500);
        } finally {
            $throwOnReject = false;
        }

        Event::assertNotDispatched(WithdrawalRejected::class);
        $this->assertSame(0, DatabaseNotification::where('type', CreatorWithdrawalStatusNotification::class)->count());
    }

    public function test_broadcast_runs_strictly_outside_open_db_transaction(): void
    {
        config(['broadcasting.default' => 'null']);

        $initialTxLevel = DB::transactionLevel();
        $insideTxLevel = null;
        $observedTxLevels = [];

        $trackCreate = true;
        CreatorWithdrawalRequest::creating(function () use (&$trackCreate, &$insideTxLevel) {
            if ($trackCreate) {
                $insideTxLevel = DB::transactionLevel();
            }
        });

        Event::listen(WithdrawalCreated::class, function () use (&$observedTxLevels) {
            $observedTxLevels[] = DB::transactionLevel();
        });

        $this->createUser('admin', isActive: true);
        $creator = $this->createUser('creator', isActive: true);
        $this->createWallet($creator, 200, 200);
        $bankId = $this->createBankAccount($creator);

        try {
            $service = app(CreatorWithdrawalServiceInterface::class);
            $service->createWithdrawalRequest($creator, [
                'amount_vnd' => 100000,
                'bank_account_id' => $bankId,
                'note' => 'Check afterCommit level',
            ]);
        } finally {
            $trackCreate = false;
        }

        // Prove broadcast executed ONLY after the service's inner DB::transaction() committed
        $this->assertSame($initialTxLevel + 1, $insideTxLevel);
        $this->assertSame([$initialTxLevel], $observedTxLevels);
    }
}
