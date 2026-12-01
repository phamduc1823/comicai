<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MarkFailedWithdrawalRequest extends FormRequest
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
            'failed_by' => ['prohibited'],
            'user_id' => ['prohibited'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'bank_error_code' => ['nullable', 'string', 'max:50'],
            'metadata' => ['nullable', 'array'],
            'metadata.bank_channel' => ['nullable', 'string', 'max:64'],
            'metadata.bank_reference' => ['nullable', 'string', 'max:120'],
            'metadata.verified_at' => ['nullable', 'string', 'max:64'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Vui lòng nhập lý do chuyển khoản ngân hàng thất bại.',
            'reason.min' => 'Lý do thất bại phải có ít nhất 3 ký tự.',
        ];
    }
}
