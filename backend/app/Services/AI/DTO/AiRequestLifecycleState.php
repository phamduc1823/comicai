<?php

namespace App\Services\AI\DTO;

/**
 * Deterministic lifecycle states for a coordinated AI request execution.
 */
enum AiRequestLifecycleState: string
{
    case PENDING = 'PENDING';
    case RESERVED = 'RESERVED';
    case PROCESSING = 'PROCESSING';
    case SUCCEEDED = 'SUCCEEDED';
    case FAILED = 'FAILED';
    case RELEASED = 'RELEASED';
    case REFUNDED = 'REFUNDED';
}
