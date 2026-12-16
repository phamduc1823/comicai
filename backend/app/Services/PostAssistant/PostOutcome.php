<?php

namespace App\Services\PostAssistant;

/**
 * Machine-readable result of a generation. Billing is decided from these codes only:
 * GENERATION_SUCCESS and PROVIDER_SAFETY_REFUSAL are charged, everything else is not.
 */
class PostOutcome
{
    public const SUCCESS = 'GENERATION_SUCCESS';

    public const BLOCKED_PRE_PROVIDER = 'CONTENT_BLOCKED_PRE_PROVIDER';

    public const SAFETY_REFUSAL = 'PROVIDER_SAFETY_REFUSAL';

    public const AUTH_ERROR = 'PROVIDER_AUTH_ERROR';

    public const TIMEOUT = 'PROVIDER_TIMEOUT';

    public const UNAVAILABLE = 'PROVIDER_UNAVAILABLE';

    public const INVALID_RESPONSE = 'INVALID_MODEL_RESPONSE';

    /** The model says the topic cannot be a community post. Not a violation, so not charged. */
    public const OFF_TOPIC = 'CONTENT_OFF_TOPIC';
}
