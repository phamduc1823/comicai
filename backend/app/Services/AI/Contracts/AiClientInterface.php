<?php

namespace App\Services\AI\Contracts;

use App\Services\AI\DTO\AiRequestOptions;
use App\Services\AI\DTO\AiResponse;

interface AiClientInterface
{
    public function isConfigured(): bool;

    public function generateContent(AiRequestOptions $options): AiResponse;

    /**
     * @param array<string, mixed> $telemetryContext
     * @return array<int, float>
     */
    public function embedContent(
        string $text,
        string $model,
        int $dimensions = 768,
        int $timeoutSeconds = 8,
        array $telemetryContext = [],
        int $maxRetries = 0
    ): array;
}
