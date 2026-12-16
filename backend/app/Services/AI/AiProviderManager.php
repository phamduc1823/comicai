<?php

namespace App\Services\AI;

use App\Models\SystemSetting;
use App\Services\AI\Contracts\AiClientInterface;
use App\Services\AI\Exceptions\AiNonRetryableException;

class AiProviderManager
{
    public const SUPPORTED_FEATURES = [
        'search',
        'chatbot',
        'post_generator',
    ];

    public function __construct(
        protected GeminiClient $geminiClient
    ) {}

    /**
     * Global AI master kill-switch: both config('ai.enabled') and SystemSetting('ai.enabled') must permit AI.
     */
    public function isGloballyEnabled(): bool
    {
        if (! (bool) config('ai.enabled', false)) {
            return false;
        }

        $settingEnabled = SystemSetting::get('ai.enabled', true);

        return filter_var($settingEnabled, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Feature-level kill-switch: requires global AI enabled, config('ai.features.<feature>'), and SystemSetting.
     */
    public function isFeatureEnabled(string $feature): bool
    {
        if (! in_array($feature, self::SUPPORTED_FEATURES, true)) {
            return false;
        }

        if (! $this->isGloballyEnabled()) {
            return false;
        }

        // The admin switch wins; the .env flag is only the default until it is first saved.
        $settingEnabled = SystemSetting::get("ai.features.{$feature}.enabled")
            ?? config("ai.features.{$feature}", false);

        return filter_var($settingEnabled, FILTER_VALIDATE_BOOLEAN);
    }

    public function getProviderName(): ?string
    {
        $provider = config('ai.provider');

        return is_string($provider) && trim($provider) !== '' ? strtolower(trim($provider)) : null;
    }

    public function isProviderReady(): bool
    {
        return $this->getProviderName() === 'gemini' && $this->geminiClient->isConfigured();
    }

    public function client(): AiClientInterface
    {
        $provider = $this->getProviderName();

        if ($provider !== 'gemini') {
            throw new AiNonRetryableException(
                'AI Provider chưa được bật hoặc không hợp lệ.',
                503,
                'AI_PROVIDER_DISABLED'
            );
        }

        return $this->geminiClient;
    }

    /**
     * Resolve and validate a target model ID for a given semantic role.
     * Enforces blocked-model guard (0-quota / deprecated) and Decisions-API separation.
     */
    public function resolveModel(string $role = 'default_text', string $operation = 'generateContent'): string
    {
        $model = match ($role) {
            'default_text' => (string) (config('ai.gemini.models.default_text') ?: config('ai.gemini.model', 'gemini-3.5-flash-lite')),
            'complex_synthesis' => (string) config('ai.gemini.models.complex_synthesis', 'gemini-3.8-flash'),
            'experimental' => $this->resolveExperimentalModel(),
            'embedding' => (string) (config('ai.gemini.models.embedding') ?: config('ai.gemini.embedding_model', 'gemini-embedding-001')),
            default => throw new AiNonRetryableException("Vai trò model '{$role}' không hợp lệ.", 400, 'AI_MODEL_ROLE_INVALID'),
        };

        $this->assertModelAllowed($model, $operation);

        return $model;
    }

    /**
     * Assert that a model ID is allowed for the requested Gemini operation.
     */
    public function assertModelAllowed(string $model, string $operation = 'generateContent'): void
    {
        $blocked = config('ai.gemini.blocked_models', ['gemini-4-neon', 'gemini-4-carbon', 'gemini-3.5-flash']);
        if (in_array($model, $blocked, true)) {
            throw new AiNonRetryableException(
                "Model '{$model}' bị chặn sử dụng (quota = 0 hoặc đã ngừng hỗ trợ).",
                400,
                'AI_MODEL_BLOCKED'
            );
        }

        $decisionsOnly = config('ai.gemini.decisions_only_models', ['gemini-decision-1']);
        if ($operation === 'generateContent' && in_array($model, $decisionsOnly, true)) {
            throw new AiNonRetryableException(
                "Model '{$model}' chỉ dành cho Decisions API và không được phép gọi qua generateContent.",
                400,
                'AI_MODEL_OPERATION_MISMATCH'
            );
        }

        $experimentalModel = (string) config('ai.gemini.models.experimental', 'gemini-4-hydrogen');
        if ($model === $experimentalModel && ! $this->isExperimentalEnabled()) {
            throw new AiNonRetryableException(
                "Model thử nghiệm '{$model}' chỉ được phép sử dụng khi có phê duyệt thử nghiệm riêng.",
                403,
                'AI_EXPERIMENTAL_MODEL_DISABLED'
            );
        }

        $allowedByOperation = config('ai.gemini.allowed_models', []);
        if (is_array($allowedByOperation) && array_key_exists($operation, $allowedByOperation)) {
            $allowedForOperation = is_array($allowedByOperation[$operation]) ? $allowedByOperation[$operation] : [];
            if (! in_array($model, $allowedForOperation, true)) {
                foreach ($allowedByOperation as $otherOperation => $otherModels) {
                    if ($otherOperation !== $operation && is_array($otherModels) && in_array($model, $otherModels, true)) {
                        throw new AiNonRetryableException(
                            "Model '{$model}' không phù hợp cho tác vụ '{$operation}'.",
                            400,
                            'AI_MODEL_OPERATION_MISMATCH'
                        );
                    }
                }

                throw new AiNonRetryableException(
                    "Model '{$model}' không nằm trong danh sách allowlist được phê duyệt cho '{$operation}'.",
                    400,
                    'AI_MODEL_NOT_ALLOWED'
                );
            }
        }
    }

    public function isExperimentalEnabled(): bool
    {
        if ((bool) config('ai.gemini.models.experimental_enabled', false)) {
            return true;
        }

        return (bool) SystemSetting::get('ai.gemini.experimental_enabled', false);
    }

    protected function resolveExperimentalModel(): string
    {
        if (! $this->isExperimentalEnabled()) {
            throw new AiNonRetryableException(
                'Model thử nghiệm gemini-4-hydrogen chưa được phê duyệt kích hoạt.',
                403,
                'AI_EXPERIMENTAL_MODEL_DISABLED'
            );
        }

        return (string) config('ai.gemini.models.experimental', 'gemini-4-hydrogen');
    }
}
