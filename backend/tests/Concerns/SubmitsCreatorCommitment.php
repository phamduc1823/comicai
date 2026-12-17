<?php

namespace Tests\Concerns;

use App\Services\PhoneVerificationService;

/** Tự bổ sung số điện thoại đã xác minh và cam kết cho các bài thử không kiểm tra riêng phần này. */
trait SubmitsCreatorCommitment
{
    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        if ($uri === '/api/creator-applications' && $data !== []) {
            $data += $this->validCommitment();
        }

        return parent::postJson($uri, $data, $headers, $options);
    }

    public function putJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        if (str_ends_with($uri, '/resubmit') && $data !== []) {
            $data += $this->validCommitment();
        }

        return parent::putJson($uri, $data, $headers, $options);
    }

    protected function validCommitment(): array
    {
        if ($user = auth()->user()) {
            app(PhoneVerificationService::class)->markVerified($user, '0912345678');
        }

        return ['phone' => '0912345678', 'accept_commitment' => true, 'accept_revenue' => true, 'consent_phone' => true];
    }
}
