<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StartProcessingWithdrawalRequest extends FormRequest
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
            'processed_by' => ['prohibited'],
            'user_id' => ['prohibited'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }
}
