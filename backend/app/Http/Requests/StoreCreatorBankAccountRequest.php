<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCreatorBankAccountRequest extends FormRequest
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
            'bank_name' => ['required', 'string', 'max:100'],
            'bank_code' => ['nullable', 'string', 'max:32'],
            'account_holder_name' => ['required', 'string', 'max:150'],
            'account_number' => ['required', 'string', 'min:6', 'max:40'],
            'branch' => ['nullable', 'string', 'max:150'],
            'is_default' => ['nullable', 'boolean'],
            'qr_image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', "max:{$maxKb}"],
        ];
    }

    public function messages(): array
    {
        return [
            'bank_name.required' => 'Vui lòng nhập tên ngân hàng.',
            'account_holder_name.required' => 'Vui lòng nhập tên chủ tài khoản.',
            'account_number.required' => 'Vui lòng nhập số tài khoản ngân hàng.',
            'account_number.min' => 'Số tài khoản ngân hàng phải có ít nhất 6 ký tự.',
            'qr_image.image' => 'Tệp QR tải lên phải là hình ảnh.',
            'qr_image.mimes' => 'Ảnh QR chỉ hỗ trợ định dạng JPG, PNG hoặc WEBP.',
            'qr_image.max' => 'Ảnh QR không được vượt quá 2MB.',
        ];
    }
}
