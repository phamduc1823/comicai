<?php

return [
    /*
     * demo: không gửi SMS, mã được trả về giao diện và ghi rõ là chế độ thử nghiệm.
     * none: chưa có nhà cung cấp SMS, hệ thống từ chối gửi mã.
     */
    'driver' => env('PHONE_OTP_DRIVER', env('APP_ENV') === 'local' ? 'demo' : 'none'),
    'code_ttl_minutes' => 5,
    'max_attempts' => 5,
    'verified_ttl_hours' => 24,
    'max_sends_per_day' => 10,
];
