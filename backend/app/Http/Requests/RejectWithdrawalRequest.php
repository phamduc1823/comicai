<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RejectWithdrawalRequest extends FormRequest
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
            'rejected_by' => ['prohibited'],
            'user_id' => ['prohibited'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Vui lòng nhập lý do từ chối yêu cầu rút tiền.',
            'reason.min' => 'Lý do từ chối phải có ít nhất 3 ký tự.',
        ];
    }
}
