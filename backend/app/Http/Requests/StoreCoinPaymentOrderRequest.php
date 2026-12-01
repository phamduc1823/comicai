<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCoinPaymentOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'package_id' => ['required', 'string', 'max:32'],
            'policy_accepted' => ['required', 'boolean', 'accepted'],
            'policy_version' => ['nullable', 'string', 'max:32'],
        ];
    }

    public function messages(): array
    {
        return [
            'package_id.required' => 'Vui lòng chọn gói Coin cần nạp.',
            'policy_accepted.required' => 'Bạn phải xác nhận đã đọc và đồng ý với Chính sách thanh toán.',
            'policy_accepted.accepted' => 'Bạn phải tích chọn đồng ý với Chính sách thanh toán của BlueToon.',
        ];
    }
}
