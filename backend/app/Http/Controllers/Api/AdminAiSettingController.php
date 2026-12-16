<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Services\AI\AiFeatureSettings;
use App\Services\AI\AiProviderManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AdminAiSettingController extends Controller
{
    public function __construct(
        protected AiFeatureSettings $settings,
        protected AiProviderManager $providerManager
    ) {}

    public function show(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $this->current()]);
    }

    public function update(Request $request): JsonResponse
    {
        $rules = ['features' => ['required', 'array:'.implode(',', array_keys(AiFeatureSettings::FEATURES))]];
        foreach (array_keys(AiFeatureSettings::FEATURES) as $feature) {
            $rules["features.{$feature}"] = ['sometimes', 'array'];
            $rules["features.{$feature}.enabled"] = ["required_with:features.{$feature}", 'boolean'];
            $rules["features.{$feature}.price"] = ["required_with:features.{$feature}", 'integer', 'min:1', 'max:10000'];
            $rules["features.{$feature}.free_limit"] = ["required_with:features.{$feature}", 'integer', 'min:0', 'max:100'];
            $rules["features.{$feature}.free_reset_hours"] = ["required_with:features.{$feature}", 'integer', 'min:0', 'max:8760'];
        }
        $features = $request->validate($rules)['features'];

        DB::transaction(function () use ($features) {
            foreach ($features as $feature => $values) {
                if (! array_key_exists($feature, AiFeatureSettings::FEATURES)) {
                    continue;
                }
                SystemSetting::set("ai.features.{$feature}.enabled", $values['enabled'], 'boolean');
                SystemSetting::set("ai.billing.coin_prices.{$feature}", $values['price'], 'integer');
                SystemSetting::set("ai.quota.features.{$feature}.free_daily_limit", $values['free_limit'], 'integer');
                SystemSetting::set("ai.quota.features.{$feature}.free_reset_hours", $values['free_reset_hours'], 'integer');
            }
        });

        Log::info('AI settings updated', ['admin_id' => $request->user()->id, 'features' => $features]);

        return response()->json(['status' => 'success', 'message' => 'Đã lưu cài đặt AI.', 'data' => $this->current()]);
    }

    /** @return array<string, mixed> never includes the API key */
    private function current(): array
    {
        $features = [];
        foreach (AiFeatureSettings::FEATURES as $key => $label) {
            $features[] = [
                'key' => $key,
                'label' => $label,
                'enabled' => (bool) filter_var(
                    SystemSetting::get("ai.features.{$key}.enabled") ?? config("ai.features.{$key}", false),
                    FILTER_VALIDATE_BOOLEAN
                ),
                'price' => $this->settings->price($key),
                'free_limit' => $this->settings->freeLimit($key),
                'free_reset_hours' => $this->settings->freeResetHours($key),
            ];
        }

        return [
            'ai_enabled' => $this->providerManager->isGloballyEnabled(),
            'provider_ready' => $this->providerManager->isProviderReady(),
            'features' => $features,
        ];
    }
}
