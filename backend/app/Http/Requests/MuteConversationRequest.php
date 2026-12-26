<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MuteConversationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'is_muted' => ['required', 'boolean'],
            'user_id' => ['prohibited'],
        ];
    }

    /**
     * Custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'is_muted.required' => 'Vui lòng chọn bật hoặc tắt thông báo.',
            'is_muted.boolean' => 'Trạng thái tắt thông báo không hợp lệ.',
            'user_id.prohibited' => 'Không được phép truyền user_id từ client.',
        ];
    }
}
