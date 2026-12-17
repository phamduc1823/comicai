<?php

namespace App\Http\Requests\Concerns;

use App\Services\PhoneVerificationService;

trait ValidatesCreatorCommitment
{
    protected function commitmentRules(): array
    {
        return [
            'phone' => [
                'required',
                'string',
                'max:20',
                function ($attribute, $value, $fail) {
                    if (! PhoneVerificationService::normalize((string) $value)) {
                        $fail('Số điện thoại phải là số di động Việt Nam gồm 10 chữ số.');
                    }
                },
            ],
            'accept_commitment' => ['required', 'accepted'],
            'accept_revenue' => ['required', 'accepted'],
            'consent_phone' => ['required', 'accepted'],
        ];
    }

    protected function commitmentMessages(): array
    {
        return [
            'phone.required' => 'Số điện thoại là bắt buộc.',
            'accept_commitment.*' => 'Bạn phải đồng ý quy định và cam kết chịu trách nhiệm về bản quyền.',
            'accept_revenue.*' => 'Bạn phải đồng ý chính sách chia doanh thu và điều kiện rút tiền.',
            'consent_phone.*' => 'Bạn phải đồng ý cho lưu số điện thoại để gửi hồ sơ.',
        ];
    }
}
