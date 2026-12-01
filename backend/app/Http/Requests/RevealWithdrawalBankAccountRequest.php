<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RevealWithdrawalBankAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && (bool) $user->is_active && $user->role === 'admin';
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'actor_id' => ['prohibited'],
            'admin_id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'withdrawal_request_id' => ['prohibited'],
            'account_number' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Vui lòng nhập lý do xem số tài khoản ngân hàng đầy đủ.',
            'reason.min' => 'Lý do xem số tài khoản ngân hàng phải có ít nhất :min ký tự.',
            'reason.max' => 'Lý do xem số tài khoản ngân hàng không được vượt quá :max ký tự.',
        ];
    }
}
