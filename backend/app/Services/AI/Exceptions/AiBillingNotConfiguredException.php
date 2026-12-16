<?php

namespace App\Services\AI\Exceptions;

class AiBillingNotConfiguredException extends AiProviderException
{
    public function __construct(string $feature)
    {
        parent::__construct(
            "Bảng giá Coin cho tính năng AI '{$feature}' chưa được phê duyệt và cấu hình.",
            422,
            'AI_BILLING_NOT_CONFIGURED'
        );
    }
}
