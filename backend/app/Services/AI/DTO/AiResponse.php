<?php

namespace App\Services\AI\DTO;

class AiResponse
{
    /**
     * @param array<string, mixed>|null $json
     * @param array<string, int> $usageMetadata
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly ?string $text,
        public readonly ?array $json,
        public readonly array $usageMetadata,
        public readonly ?string $finishReason,
        public readonly int $latencyMs,
        public readonly int $httpStatus,
        public readonly string $model,
        public readonly array $raw = [],
        public readonly ?string $requestId = null,
    ) {}

    public function isTruncated(): bool
    {
        return $this->finishReason === 'MAX_TOKENS';
    }

    public function isSafetyBlocked(): bool
    {
        return in_array($this->finishReason, ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII'], true);
    }
}
