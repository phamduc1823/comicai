<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePaymentSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && $this->user()->role === 'admin';
    }

    public function rules(): array
    {
        return [
            'bank_name' => ['required', 'string', 'max:100'],
            'bank_bin' => ['required', 'string', 'max:20'],
            'account_number' => ['required', 'string', 'max:64'],
            'account_name' => ['required', 'string', 'max:128'],
            'qr_image_path' => ['nullable', 'string', 'max:255'],
            'email_notification' => ['nullable', 'email', 'max:190'],
            'email_notification_enabled' => ['required', 'boolean'],
            'qr_expiration_minutes' => ['required', 'integer', 'min:5', 'max:120'],
            'payment_notice' => ['nullable', 'string', 'max:1000'],
            'policy_version' => ['required', 'string', 'max:32'],
            'policy_content' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'bank_name.required' => 'Tên ngân hàng không được để trống.',
            'bank_bin.required' => 'Mã BIN ngân hàng không được để trống.',
            'account_number.required' => 'Số tài khoản không được để trống.',
            'account_name.required' => 'Tên chủ tài khoản không được để trống.',
            'email_notification.email' => 'Địa chỉ email nhận thông báo không đúng định dạng.',
            'qr_expiration_minutes.min' => 'Thời hạn QR tối thiểu là 5 phút.',
            'qr_expiration_minutes.max' => 'Thời hạn QR tối đa là 120 phút.',
            'policy_content.required' => 'Nội dung chính sách thanh toán không được để trống.',
        ];
    }
}
