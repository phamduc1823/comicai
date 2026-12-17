<?php

namespace App\Services;

use App\Exceptions\CreatorManagementException;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class PhoneVerificationService
{
    /** Chuẩn hóa số di động Việt Nam về dạng 0xxxxxxxxx; trả null nếu không hợp lệ. */
    public static function normalize(?string $phone): ?string
    {
        $digits = preg_replace('/[\s.\-()]/', '', (string) $phone);
        $digits = preg_replace('/^(\+?84)(?=[35789]\d{8}$)/', '0', $digits);

        return preg_match('/^0[35789]\d{8}$/', $digits) ? $digits : null;
    }

    /**
     * @return string|null mã xác minh, chỉ khác null ở chế độ demo
     */
    public function sendCode(User $user, string $phone): ?string
    {
        if (! $user->email_verified_at) {
            throw new CreatorManagementException('Bạn cần xác minh email trước khi xác minh số điện thoại.', 422, 'EMAIL_NOT_VERIFIED');
        }

        if (config('phone_otp.driver') !== 'demo') {
            throw new CreatorManagementException('Hệ thống chưa kết nối dịch vụ SMS nên chưa thể gửi mã. Vui lòng thử lại sau.', 503, 'SMS_NOT_CONFIGURED');
        }

        $limitKey = "phone-otp:{$user->id}";
        if (RateLimiter::tooManyAttempts($limitKey, (int) config('phone_otp.max_sends_per_day'))) {
            throw new CreatorManagementException('Bạn đã yêu cầu quá nhiều mã trong ngày. Vui lòng thử lại vào ngày mai.', 429, 'OTP_LIMIT');
        }
        RateLimiter::hit($limitKey, 86400);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $ttl = now()->addMinutes((int) config('phone_otp.code_ttl_minutes'));
        Cache::put($this->codeKey($user), ['phone' => $phone, 'hash' => Hash::make($code)], $ttl);
        Cache::put($this->attemptKey($user), 0, $ttl);

        return $code;
    }

    public function verifyCode(User $user, string $phone, string $code): void
    {
        $stored = Cache::get($this->codeKey($user));
        if (! $stored || $stored['phone'] !== $phone) {
            throw new CreatorManagementException('Mã đã hết hạn hoặc không thuộc số điện thoại này. Vui lòng lấy mã mới.', 422, 'OTP_EXPIRED');
        }

        // Tăng trước khi so khớp để nhiều yêu cầu song song không vượt được giới hạn.
        if (Cache::increment($this->attemptKey($user)) > (int) config('phone_otp.max_attempts')) {
            Cache::forget($this->codeKey($user));
            throw new CreatorManagementException('Bạn đã nhập sai quá nhiều lần. Vui lòng lấy mã mới.', 422, 'OTP_TOO_MANY_ATTEMPTS');
        }

        if (! Hash::check($code, $stored['hash'])) {
            throw new CreatorManagementException('Mã xác minh không đúng.', 422, 'OTP_INVALID');
        }

        Cache::forget($this->codeKey($user));
        $this->markVerified($user, $phone);
    }

    public function markVerified(User $user, string $phone): void
    {
        Cache::put(
            $this->verifiedKey($user),
            ['phone' => $phone, 'at' => now()->toIso8601String()],
            now()->addHours((int) config('phone_otp.verified_ttl_hours'))
        );
    }

    /** Thời điểm số này được xác minh, hoặc null nếu chưa xác minh. */
    public function verifiedAt(User $user, string $phone): ?string
    {
        $verified = Cache::get($this->verifiedKey($user));

        return $verified && $verified['phone'] === $phone ? $verified['at'] : null;
    }

    private function codeKey(User $user): string
    {
        return "creator_phone_code:{$user->id}";
    }

    private function attemptKey(User $user): string
    {
        return "creator_phone_attempts:{$user->id}";
    }

    private function verifiedKey(User $user): string
    {
        return "creator_phone_verified:{$user->id}";
    }
}
