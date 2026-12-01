<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCreatorBankAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $maxKb = (int) config('coin.withdrawal.qr_max_kb', 2048);

        return [
            'user_id' => ['prohibited'],
            'bank_name' => ['sometimes', 'required', 'string', 'max:100'],
            'bank_code' => ['nullable', 'string', 'max:32'],
            'account_holder_name' => ['sometimes', 'required', 'string', 'max:150'],
            'account_number' => ['sometimes', 'required', 'string', 'min:6', 'max:40'],
            'branch' => ['nullable', 'string', 'max:150'],
            'is_default' => ['sometimes', 'boolean'],
            'remove_qr' => ['nullable', 'boolean'],
            'qr_image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', "max:{$maxKb}"],
        ];
    }
}
