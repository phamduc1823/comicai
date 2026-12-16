<?php

namespace App\Services\AI;

use App\Models\SystemSetting;
use App\Services\AI\Contracts\AiCoinBillingServiceInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Admin-adjustable switches, prices and free allowance of the user-facing AI features.
 * Stored in system_settings; anything not set there keeps its configured default.
 */
class AiFeatureSettings
{
    public const FEATURES = [
        'search' => 'Tìm kiếm truyện bằng AI (trang chủ)',
        'chatbot' => 'Chat với AI (Trợ lý BlueToon)',
        'post_generator' => 'AI hỗ trợ viết bài cộng đồng',
    ];

    public function __construct(protected AiCoinBillingServiceInterface $billing) {}

    public function price(string $feature): int
    {
        return (int) $this->billing->getApprovedPrice($feature);
    }

    public function freeLimit(string $feature): int
    {
        $value = SystemSetting::get("ai.quota.features.{$feature}.free_daily_limit")
            ?? config("ai.quota.features.{$feature}.free_daily_limit", 1);

        return max(0, (int) $value);
    }

    /** Hours until a used free turn comes back; 0 means every day at 00:00. */
    public function freeResetHours(string $feature): int
    {
        return max(0, (int) SystemSetting::get("ai.quota.features.{$feature}.free_reset_hours", 0));
    }

    /**
     * Narrow a request table to this user's free turns that still count.
     */
    public function scopeUsedFree(Builder $query, string $feature, int $userId, string $today): Builder
    {
        $hours = $this->freeResetHours($feature);
        $query->where('user_id', $userId)->whereNotNull('free_slot');

        return $hours > 0
            ? $query->where('created_at', '>', now()->subHours($hours))
            : $query->where('quota_date', $today);
    }

    /** When the next free turn comes back. */
    public function nextFreeAt(Builder $used, string $feature, string $dailyReset): string
    {
        $hours = $this->freeResetHours($feature);
        $oldest = $hours > 0 ? $used->min('created_at') : null;

        return $oldest === null ? $dailyReset : CarbonImmutable::parse($oldest)->addHours($hours)->toIso8601String();
    }
}
