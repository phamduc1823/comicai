<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReconcileWalletWithdrawableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->role === 'admin';
    }

    public function rules(): array
    {
        return [
            'balance' => ['prohibited'],
            'user_id' => ['prohibited'],
            'wallet_id' => ['prohibited'],
            'admin_id' => ['prohibited'],
            'target_withdrawable_balance' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'evidence_reference' => ['required', 'string', 'min:3', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function messages(): array
    {
        return [
            'target_withdrawable_balance.required' => 'Vui lòng nhập số dư withdrawable mục tiêu sau đối soát.',
            'target_withdrawable_balance.integer' => 'Số dư withdrawable phải là số nguyên Coin.',
            'target_withdrawable_balance.min' => 'Số dư withdrawable không được âm.',
            'reason.required' => 'Vui lòng nhập lý do điều chỉnh đối soát.',
            'reason.min' => 'Lý do đối soát phải có ít nhất 10 ký tự.',
            'evidence_reference.required' => 'Vui lòng nhập mã/căn cứ đối soát hợp lệ.',
        ];
    }
}
