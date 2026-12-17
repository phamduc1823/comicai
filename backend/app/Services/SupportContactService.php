<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Tài khoản "Hỗ trợ hệ thống" trong mục Tin nhắn: quản trị viên đang hoạt động lâu nhất.
 * Người dùng chỉ thấy tên "Hỗ trợ hệ thống", không thấy tên và ảnh của quản trị viên.
 */
class SupportContactService
{
    public const NAME = 'Hỗ trợ hệ thống';

    public static function user(): ?User
    {
        return once(fn () => User::query()->where('role', 'admin')->where('is_active', true)->orderBy('id')->first());
    }

    public static function isSupport(int $userId): bool
    {
        return self::user()?->id === $userId;
    }

    /** Thông tin người đối thoại, đã thay tên nếu đó là tài khoản hỗ trợ. */
    public static function summary(User $other, ?User $viewer): array
    {
        if ($other->role === 'admin' && $viewer?->role !== 'admin' && self::isSupport($other->id)) {
            return ['id' => $other->id, 'name' => self::NAME, 'avatar_path' => null, 'avatar_url' => null, 'role' => 'support'];
        }

        $path = $other->avatar_path;

        return [
            'id' => $other->id,
            'name' => $other->name,
            'avatar_path' => $path,
            'avatar_url' => ! $path || str_starts_with($path, 'http') ? ($path ?: null) : Storage::disk('public')->url($path),
            'role' => $other->role,
        ];
    }
}
