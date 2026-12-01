<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdatePaymentSettingsRequest;
use App\Services\Contracts\CoinPaymentServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminPaymentSettingController extends Controller
{
    public function __construct(
        protected CoinPaymentServiceInterface $paymentService
    ) {}

    /**
     * Retrieve current payment settings.
     */
    public function show(): JsonResponse
    {
        $settings = $this->paymentService->getSettings();

        return response()->json([
            'status' => 'success',
            'data' => $settings,
        ]);
    }

    /**
     * Update payment configuration.
     */
    public function update(UpdatePaymentSettingsRequest $request): JsonResponse
    {
        $admin = $request->user();
        $validated = $request->validated();

        $settings = $this->paymentService->updateSettings($validated, $admin);

        return response()->json([
            'status' => 'success',
            'message' => 'Cập nhật cấu hình thanh toán thành công.',
            'data' => $settings,
        ]);
    }

    /**
     * Send test notification email.
     */
    public function testEmail(Request $request): JsonResponse
    {
        $admin = $request->user();
        $request->validate([
            'email' => ['required', 'email'],
        ], [
            'email.required' => 'Vui lòng cung cấp email nhận thư thử nghiệm.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
        ]);

        $email = $request->string('email');
        $this->paymentService->sendTestEmail($email, $admin);

        return response()->json([
            'status' => 'success',
            'message' => "Đã gửi email thử nghiệm thành công tới địa chỉ '{$email}'.",
        ]);
    }
}
