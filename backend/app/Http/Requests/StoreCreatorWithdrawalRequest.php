<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCreatorWithdrawalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $minVnd = (int) config('coin.withdrawal.min_vnd', 50000);

        return [
            'user_id' => ['prohibited'],
            'amount_coin' => ['prohibited'],
            'status' => ['prohibited'],
            'exchange_rate' => ['prohibited'],
            'fee_vnd' => ['prohibited'],
            'net_amount_vnd' => ['prohibited'],
            'amount_vnd' => ['required', 'integer', "min:{$minVnd}"],
            'bank_account_id' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function messages(): array
    {
        $minFormatted = number_format((int) config('coin.withdrawal.min_vnd', 50000), 0, ',', '.');

        return [
            'amount_vnd.required' => 'Vui lòng nhập hoặc chọn số tiền muốn rút.',
            'amount_vnd.integer' => 'Số tiền rút phải là số nguyên VNĐ.',
            'amount_vnd.min' => "Số tiền rút tối thiểu là {$minFormatted} VNĐ.",
            'bank_account_id.required' => 'Vui lòng chọn tài khoản ngân hàng nhận tiền.',
        ];
    }
}
