<?php

namespace Tests\Feature;

use App\Events\CoinPaymentApproved;
use App\Events\CoinPaymentSubmitted;
use App\Events\NotificationCreated;
use App\Mail\CoinPaymentConfirmedUserMail;
use App\Mail\NewCoinPaymentOrderAdminMail;
use App\Models\CoinPaymentAudit;
use App\Models\CoinPaymentOrder;
use App\Models\CoinPaymentSetting;
use App\Models\CoinTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\CoinPaymentApprovedNotification;
use App\Notifications\CoinPaymentSubmittedNotification;
use App\Services\CoinPaymentService;
use App\Services\Contracts\WalletServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CoinPaymentOrderTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $reader;
    protected User $otherReader;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->admin = User::create([
            'name' => 'Admin Boss',
            'email' => 'admin@bluetoon.com',
            'password' => 'secret123',
        ]);
        $this->admin->role = 'admin';
        $this->admin->is_active = true;
        $this->admin->save();

        $this->reader = User::create([
            'name' => 'Phạm Việt Đức',
            'email' => 'phamvietduc@gmail.com',
            'password' => 'secret123',
        ]);
        $this->reader->role = 'reader';
        $this->reader->is_active = true;
        $this->reader->save();

        $this->otherReader = User::create([
            'name' => 'Nguyễn Văn A',
            'email' => 'nguyenvana@gmail.com',
            'password' => 'secret123',
        ]);
        $this->otherReader->role = 'reader';
        $this->otherReader->is_active = true;
        $this->otherReader->save();
    }

    public function test_username_normalization_removes_accents_and_uppercases(): void
    {
        $normalized = CoinPaymentService::normalizeTransferName('Phạm Việt Đức');
        $this->assertEquals('PHAMVIETDUC', $normalized);

        $normalizedSpecial = CoinPaymentService::normalizeTransferName('Lê  Thị-Hoa #123');
        $this->assertEquals('LETHIHOA123', $normalizedSpecial);
    }

    public function test_order_code_generation_creates_eight_character_alphanumeric_code(): void
    {
        $code = CoinPaymentService::generateOrderCode();
        $this->assertEquals(8, strlen($code));
        $this->assertStringStartsWith('BT', $code);
        $this->assertMatchesRegularExpression('/^BT[A-Z0-9]{6}$/', $code);
    }

    public function test_user_can_create_payment_order_when_policy_is_accepted(): void
    {
        $response = $this->actingAs($this->reader, 'sanctum')->postJson('/api/wallet/payment-orders', [
            'package_id' => 'pkg_100',
            'policy_accepted' => true,
            'policy_version' => 'v1.0',
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'package_id' => 'pkg_100',
                    'coin_amount' => 100,
                    'payment_amount' => 95000,
                    'status' => 'pending',
                    'policy_version' => 'v1.0',
                ],
            ]);

        $orderCode = $response->json('data.order_code');
        $transferContent = $response->json('data.transfer_content');

        $this->assertEquals("PHAMVIETDUC {$orderCode} NAPCOIN", $transferContent);
        $this->assertDatabaseHas('coin_payment_orders', [
            'order_code' => $orderCode,
            'user_id' => $this->reader->id,
            'status' => 'pending',
            'payment_amount' => 95000,
            'coin_amount' => 100,
        ]);

        $this->assertDatabaseHas('coin_payment_audits', [
            'action' => 'created',
            'new_status' => 'pending',
        ]);
    }

    public function test_creating_order_is_rejected_if_policy_not_accepted(): void
    {
        $response = $this->actingAs($this->reader, 'sanctum')->postJson('/api/wallet/payment-orders', [
            'package_id' => 'pkg_100',
            'policy_accepted' => false,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['policy_accepted']);
    }

    public function test_creating_order_with_invalid_package_is_rejected(): void
    {
        $response = $this->actingAs($this->reader, 'sanctum')->postJson('/api/wallet/payment-orders', [
            'package_id' => 'fake_999999_coins',
            'policy_accepted' => true,
        ]);

        $response->assertStatus(422);
    }

    public function test_user_can_view_own_orders_and_cannot_view_others_orders(): void
    {
        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BT123456',
            'package_id' => 'pkg_50',
            'coin_amount' => 50,
            'payment_amount' => 50000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BT123456 NAPCOIN',
            'status' => 'pending',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);

        // Own order access
        $res = $this->actingAs($this->reader, 'sanctum')->getJson("/api/wallet/payment-orders/{$order->id}");
        $res->assertStatus(200)->assertJson(['data' => ['id' => $order->id]]);

        // Other reader access blocked by anti-IDOR
        $otherRes = $this->actingAs($this->otherReader, 'sanctum')->getJson("/api/wallet/payment-orders/{$order->id}");
        $otherRes->assertStatus(404);
    }

    public function test_user_can_cancel_unconfirmed_order(): void
    {
        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BT888888',
            'package_id' => 'pkg_20',
            'coin_amount' => 20,
            'payment_amount' => 20000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BT888888 NAPCOIN',
            'status' => 'pending',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);

        $res = $this->actingAs($this->reader, 'sanctum')->postJson("/api/wallet/payment-orders/{$order->id}/cancel");
        $res->assertStatus(200);

        $order->refresh();
        $this->assertEquals('cancelled', $order->status);
    }

    public function test_user_can_mark_transferred_awaiting_verification(): void
    {
        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BT777777',
            'package_id' => 'pkg_20',
            'coin_amount' => 20,
            'payment_amount' => 20000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BT777777 NAPCOIN',
            'status' => 'pending',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);

        $res = $this->actingAs($this->reader, 'sanctum')->postJson("/api/wallet/payment-orders/{$order->id}/transferred");
        $res->assertStatus(200);

        $order->refresh();
        $this->assertEquals('awaiting_verification', $order->status);
    }

    public function test_admin_can_confirm_order_and_coins_are_credited_atomically(): void
    {
        $wallet = app(WalletServiceInterface::class)->getOrCreateWallet($this->reader);
        $initialBalance = (int) $wallet->balance;

        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BT999999',
            'package_id' => 'pkg_100',
            'coin_amount' => 100,
            'payment_amount' => 95000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BT999999 NAPCOIN',
            'status' => 'awaiting_verification',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);

        $res = $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/coin-payment-orders/{$order->id}/confirm", [
            'bank_reference' => 'FT26112912345678',
            'note' => 'Đã kiểm tra tài khoản MBBank khớp 95.000đ',
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'id' => $order->id,
                    'status' => 'paid',
                    'bank_reference' => 'FT26112912345678',
                    'verified_by' => $this->admin->id,
                ],
            ]);

        $wallet->refresh();
        $this->assertEquals($initialBalance + 100, $wallet->balance);

        $this->assertDatabaseHas('coin_transactions', [
            'user_id' => $this->reader->id,
            'type' => 'bank_transfer_topup',
            'amount' => 100,
            'idempotency_key' => 'topup_order_BT999999',
        ]);

        $this->assertDatabaseHas('coin_payment_audits', [
            'payment_order_id' => $order->id,
            'admin_id' => $this->admin->id,
            'action' => 'confirmed',
            'new_status' => 'paid',
        ]);
    }

    public function test_admin_cannot_confirm_order_twice(): void
    {
        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BT111111',
            'package_id' => 'pkg_10',
            'coin_amount' => 10,
            'payment_amount' => 10000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BT111111 NAPCOIN',
            'status' => 'pending',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);

        // First confirmation
        $res1 = $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/coin-payment-orders/{$order->id}/confirm", [
            'bank_reference' => 'REF001',
        ]);
        $res1->assertStatus(200);

        // Second confirmation attempt fails
        $res2 = $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/coin-payment-orders/{$order->id}/confirm", [
            'bank_reference' => 'REF002',
        ]);
        $res2->assertStatus(422);
    }

    public function test_admin_can_reject_order_with_reason(): void
    {
        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BT222222',
            'package_id' => 'pkg_10',
            'coin_amount' => 10,
            'payment_amount' => 10000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BT222222 NAPCOIN',
            'status' => 'pending',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);

        $res = $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/coin-payment-orders/{$order->id}/reject", [
            'reason' => 'Không tìm thấy tiền vào tài khoản ngân hàng sau 24h đối chiếu.',
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'status' => 'rejected',
                    'rejection_reason' => 'Không tìm thấy tiền vào tài khoản ngân hàng sau 24h đối chiếu.',
                ],
            ]);

        $order->refresh();
        $this->assertEquals('rejected', $order->status);
    }

    public function test_admin_payment_settings_crud(): void
    {
        // Get settings
        $getRes = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/settings/payment');
        $getRes->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'bank_name',
                    'bank_bin',
                    'account_number',
                    'account_name',
                    'email_notification',
                    'email_notification_enabled',
                    'qr_expiration_minutes',
                ],
            ]);

        // Update settings
        $putRes = $this->actingAs($this->admin, 'sanctum')->putJson('/api/admin/settings/payment', [
            'bank_name' => 'Vietcombank (VCB)',
            'bank_bin' => '970436',
            'account_number' => '999988887777',
            'account_name' => 'PHAM VIET DUC',
            'email_notification' => 'finance@bluetoon.com',
            'email_notification_enabled' => true,
            'qr_expiration_minutes' => 15,
            'payment_notice' => 'Chuyển tiền nhanh 24/7',
            'policy_version' => 'v1.1',
            'policy_content' => 'Quy định mới cập nhật',
        ]);

        $putRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'bank_name' => 'Vietcombank (VCB)',
                    'account_number' => '999988887777',
                    'qr_expiration_minutes' => 15,
                ],
            ]);
    }

    public function test_admin_cannot_confirm_expired_order(): void
    {
        $wallet = app(WalletServiceInterface::class)->getOrCreateWallet($this->reader);
        $initialBalance = (int) $wallet->balance;

        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BTEXP001',
            'package_id' => 'pkg_50',
            'coin_amount' => 50,
            'payment_amount' => 50000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BTEXP001 NAPCOIN',
            'status' => 'pending',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->subMinutes(5), // Already expired
        ]);

        $res = $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/coin-payment-orders/{$order->id}/confirm", [
            'bank_reference' => 'EXP_REF_01',
        ]);

        $res->assertStatus(422)
            ->assertJson([
                'message' => 'Giao dịch này đã hết hạn thanh toán. Không thể duyệt giao dịch.',
            ]);

        $wallet->refresh();
        $this->assertEquals($initialBalance, $wallet->balance);

        $order->refresh();
        $this->assertEquals('expired', $order->status);
        $this->assertDatabaseMissing('coin_transactions', [
            'idempotency_key' => 'topup_order_BTEXP001',
        ]);
    }

    public function test_admin_cannot_reject_expired_order(): void
    {
        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BTEXP002',
            'package_id' => 'pkg_20',
            'coin_amount' => 20,
            'payment_amount' => 20000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BTEXP002 NAPCOIN',
            'status' => 'pending',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->subMinutes(1),
        ]);

        $res = $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/coin-payment-orders/{$order->id}/reject", [
            'reason' => 'Từ chối sau khi hết hạn',
        ]);

        $res->assertStatus(422)
            ->assertJson([
                'message' => 'Giao dịch này đã hết hạn thanh toán. Không thể từ chối giao dịch.',
            ]);

        $order->refresh();
        $this->assertEquals('expired', $order->status);
    }

    public function test_user_cannot_mark_transferred_on_expired_order(): void
    {
        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BTEXP003',
            'package_id' => 'pkg_10',
            'coin_amount' => 10,
            'payment_amount' => 10000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BTEXP003 NAPCOIN',
            'status' => 'pending',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->subMinutes(2),
        ]);

        $res = $this->actingAs($this->reader, 'sanctum')->postJson("/api/wallet/payment-orders/{$order->id}/transferred");
        $res->assertStatus(422)
            ->assertJson([
                'message' => 'Giao dịch này đã hết hạn thanh toán.',
            ]);
    }

    private function makeOrder(string $code, string $status, \DateTimeInterface $expiresAt): CoinPaymentOrder
    {
        return CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => $code,
            'package_id' => 'pkg_50',
            'coin_amount' => 50,
            'payment_amount' => 50000,
            'bank_account_number' => '0000000000',
            'bank_account_name' => 'TAI KHOAN KIEM THU',
            'transfer_content' => "DOCGIA {$code} NAPCOIN",
            'status' => $status,
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => $expiresAt,
        ]);
    }

    public function test_order_marked_transferred_survives_deadline_and_can_be_confirmed(): void
    {
        $wallet = app(WalletServiceInterface::class)->getOrCreateWallet($this->reader);
        $initialBalance = (int) $wallet->balance;
        $order = $this->makeOrder('BTWAIT01', 'pending', now()->addMinutes(15));

        $this->actingAs($this->reader, 'sanctum')
            ->postJson("/api/wallet/payment-orders/{$order->id}/transferred")
            ->assertOk();

        $this->travel(5)->hours();

        // Mọi màn hình từng tự đánh dấu hết hạn đều phải giữ nguyên trạng thái chờ xác minh
        $this->getJson('/api/wallet/payment-orders')->assertOk();
        $this->getJson("/api/wallet/payment-orders/{$order->id}")->assertOk();
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/coin-payment-orders')->assertOk();
        $this->getJson("/api/admin/coin-payment-orders/{$order->id}")->assertOk();
        $this->assertEquals('awaiting_verification', $order->fresh()->status);

        $this->postJson("/api/admin/coin-payment-orders/{$order->id}/confirm", ['bank_reference' => 'LATE_REF_01'])->assertOk();

        $this->assertEquals('paid', $order->fresh()->status);
        $this->assertEquals($initialBalance + 50, (int) $wallet->fresh()->balance);

        // Duyệt lần hai không cộng thêm Coin
        $this->postJson("/api/admin/coin-payment-orders/{$order->id}/confirm")->assertStatus(422);
        $this->assertEquals($initialBalance + 50, (int) $wallet->fresh()->balance);
    }

    public function test_admin_can_reject_awaiting_order_after_deadline(): void
    {
        $order = $this->makeOrder('BTWAIT02', 'awaiting_verification', now()->subHours(3));

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/coin-payment-orders/{$order->id}/reject", ['reason' => 'Không nhận được tiền'])
            ->assertOk();

        $this->assertEquals('rejected', $order->fresh()->status);
    }

    public function test_listing_still_expires_overdue_pending_orders(): void
    {
        $order = $this->makeOrder('BTWAIT03', 'pending', now()->subMinute());

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/coin-payment-orders')->assertOk();

        $this->assertEquals('expired', $order->fresh()->status);
    }

    public function test_overdue_awaiting_orders_count_toward_active_order_limit(): void
    {
        foreach (range(1, 5) as $i) {
            $this->makeOrder("BTLIM00{$i}", 'awaiting_verification', now()->subHour());
        }

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->expectExceptionMessage('Bạn đang có nhiều đơn nạp Coin đang chờ xử lý');
        app(CoinPaymentService::class)->createOrder($this->reader, 'pkg_50', true);
    }

    public function test_user_mark_transferred_dispatches_email_and_realtime_events_to_admin(): void
    {
        Event::fake([NotificationCreated::class, CoinPaymentSubmitted::class]);

        CoinPaymentSetting::query()->update([
            'email_notification' => 'admin_test@bluetoon.com',
            'email_notification_enabled' => true,
        ]);

        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BTREAL01',
            'package_id' => 'pkg_100',
            'coin_amount' => 100,
            'payment_amount' => 95000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BTREAL01 NAPCOIN',
            'status' => 'pending',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->addMinutes(15),
        ]);

        $res = $this->actingAs($this->reader, 'sanctum')->postJson("/api/wallet/payment-orders/{$order->id}/transferred");
        $res->assertStatus(200);

        // Verify Email queued/sent to Admin
        Mail::assertQueued(NewCoinPaymentOrderAdminMail::class, function ($mail) {
            return $mail->order->order_code === 'BTREAL01';
        });

        // Verify DatabaseNotification created for active admin
        $this->assertEquals(1, $this->admin->notifications()->where('type', CoinPaymentSubmittedNotification::class)->count());
        $notif = $this->admin->notifications()->where('type', CoinPaymentSubmittedNotification::class)->first();
        $this->assertEquals('coin_payment_submitted', $notif->data['kind']);
        $this->assertEquals('/admin/coin-orders', $notif->data['target']['url']);

        // Verify Realtime event NotificationCreated dispatched to admin
        Event::assertDispatched(NotificationCreated::class, function ($event) {
            return $event->recipientId === $this->admin->id
                && $event->notificationPayload['type'] === 'coin_payment_submitted';
        });

        // Verify Dedicated CoinPaymentSubmitted event dispatched
        Event::assertDispatched(CoinPaymentSubmitted::class, function ($event) {
            return $event->order->order_code === 'BTREAL01'
                && $event->order->payment_amount === 95000;
        });
    }

    public function test_admin_confirm_dispatches_realtime_notification_and_event_to_user(): void
    {
        Event::fake([NotificationCreated::class, CoinPaymentApproved::class]);

        $order = CoinPaymentOrder::create([
            'user_id' => $this->reader->id,
            'order_code' => 'BTREAL02',
            'package_id' => 'pkg_200',
            'coin_amount' => 200,
            'payment_amount' => 190000,
            'bank_account_number' => '0383389807',
            'bank_account_name' => 'PHAM VIET DUC',
            'transfer_content' => 'PHAMVIETDUC BTREAL02 NAPCOIN',
            'status' => 'awaiting_verification',
            'policy_version' => 'v1.0',
            'policy_accepted_at' => now(),
            'expires_at' => now()->addMinutes(15),
        ]);

        $res = $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/coin-payment-orders/{$order->id}/confirm", [
            'bank_reference' => 'REF_REALTIME_02',
        ]);
        $res->assertStatus(200);

        // Verify confirmation email sent to user
        Mail::assertSent(CoinPaymentConfirmedUserMail::class, function ($mail) {
            return $mail->order->order_code === 'BTREAL02';
        });

        // Verify DatabaseNotification created for reader
        $this->assertEquals(1, $this->reader->notifications()->where('type', CoinPaymentApprovedNotification::class)->count());
        $notif = $this->reader->notifications()->where('type', CoinPaymentApprovedNotification::class)->first();
        $this->assertEquals('coin_payment_approved', $notif->data['kind']);
        $this->assertEquals('/wallet', $notif->data['target']['url']);
        $this->assertEquals(200, $notif->data['meta']['coin_amount']);

        // Verify Realtime NotificationCreated dispatched to user
        Event::assertDispatched(NotificationCreated::class, function ($event) {
            return $event->recipientId === $this->reader->id
                && $event->notificationPayload['type'] === 'coin_payment_approved';
        });

        // Verify CoinPaymentApproved event dispatched
        Event::assertDispatched(CoinPaymentApproved::class, function ($event) {
            return $event->order->order_code === 'BTREAL02'
                && $event->order->coin_amount === 200;
        });
    }
}
