<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreErrorFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'error_code' => [
                'required',
                'string',
                'max:50',
            ],
            'error_reference' => [
                'nullable',
                'string',
                'max:50',
            ],
            'url' => [
                'required',
                'string',
                'max:2000',
            ],
            'description' => [
                'required',
                'string',
                'min:3',
                'max:2000',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'error_code.required' => 'Mã lỗi không được để trống.',
            'url.required' => 'Đường dẫn xảy ra lỗi không được để trống.',
            'description.required' => 'Vui lòng nhập mô tả sự cố bạn gặp phải.',
            'description.min' => 'Mô tả sự cố phải có ít nhất 3 ký tự.',
            'description.max' => 'Mô tả sự cố không được vượt quá 2000 ký tự.',
        ];
    }
}
