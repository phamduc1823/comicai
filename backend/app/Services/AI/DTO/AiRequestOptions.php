<?php

namespace App\Services\AI\DTO;

class AiRequestOptions
{
    /**
     * @param array<int, array<string, mixed>> $parts User content parts (text, inlineData, etc.)
     * @param array<string, mixed>|null $responseSchema Optional JSON Schema for structured output
     * @param array<int, array<string, mixed>>|null $safetySettings Optional Gemini safety settings
     * @param array<string, mixed> $telemetryContext Optional usage tracking context (user_id, actor_type, actor_key_hash, reference_type, reference_id)
     */
    public function __construct(
        public readonly string $taskType,
        public readonly string $model,
        public readonly array $parts,
        public readonly ?string $systemInstruction = null,
        public readonly ?string $promptVersion = null,
        public readonly int $maxOutputTokens = 1024,
        public readonly ?string $responseMimeType = null,
        public readonly ?array $responseSchema = null,
        public readonly ?float $temperature = null,
        public readonly ?string $thinkingLevel = null,
        public readonly ?array $safetySettings = null,
        public readonly int $timeoutSeconds = 8,
        public readonly int $maxRetries = 0,
        public readonly array $telemetryContext = [],
        public readonly ?string $requestId = null,
    ) {}
}
