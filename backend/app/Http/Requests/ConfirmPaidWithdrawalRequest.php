<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmPaidWithdrawalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->role === 'admin';
    }

    public function rules(): array
    {
        return [
            'status' => ['prohibited'],
            'actor_id' => ['prohibited'],
            'actor_role' => ['prohibited'],
            'paid_by' => ['prohibited'],
            'user_id' => ['prohibited'],
            'amount_coin' => ['prohibited'],
            'bank_transaction_reference' => ['nullable', 'string', 'max:120'],
            'reason' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }
}
