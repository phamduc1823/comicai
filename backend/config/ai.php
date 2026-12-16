<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Global AI Master Switch & Provider Configuration (Phase 0 Foundation)
    |--------------------------------------------------------------------------
    |
    | External AI API calls are disabled by default. `AI_ENABLED` is the global
    | kill-switch; individual feature flags under `features.*` control each
    | capability independently alongside dynamic `SystemSetting` overrides.
    |
    */

    'enabled' => (bool) env('AI_ENABLED', false),

    'provider' => env('AI_PROVIDER', 'gemini'),

    'timeout' => (int) env('AI_REQUEST_TIMEOUT', 8),

    'query_embedding_cache_ttl' => (int) env('AI_QUERY_EMBEDDING_CACHE_TTL', 86400 * 7),

    'features' => [
        'search' => (bool) env('AI_SEARCH_ENABLED', false),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'verify_ssl' => env('AI_VERIFY_SSL', true),
        'timeout' => (int) env('AI_REQUEST_TIMEOUT', 8),
        'async_timeout' => (int) env('AI_ASYNC_TIMEOUT', 30),
        'query_embedding_cache_ttl' => (int) env('AI_QUERY_EMBEDDING_CACHE_TTL', 86400 * 7),

        // Backward-compatible keys
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'embedding_model' => env('GEMINI_EMBEDDING_MODEL', 'gemini-embedding-001'),
        'embedding_dimensions' => (int) env('GEMINI_EMBEDDING_DIMENSIONS', 768),

        // Approved Phase 0 model routing
        'models' => [
            'default_text' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
            'complex_synthesis' => env('GEMINI_COMPLEX_MODEL', 'gemini-3.8-flash'),
            'experimental' => env('GEMINI_EXPERIMENTAL_MODEL', 'gemini-4-hydrogen'),
            'experimental_enabled' => (bool) env('GEMINI_EXPERIMENTAL_ENABLED', false),
            'embedding' => env('GEMINI_EMBEDDING_MODEL', 'gemini-embedding-001'),
        ],

        // Explicit operation allowlist (only approved models may be invoked per purpose)
        'allowed_models' => [
            'generateContent' => [
                'gemini-3.5-flash-lite',
                'gemini-3.8-flash',
                'gemini-4-hydrogen',
            ],
            'embedContent' => [
                'gemini-embedding-001',
            ],
        ],

        // Disallowed models: quota = 0 (4-neon, 4-carbon) or deprecated (3.5-flash)
        'blocked_models' => [
            'gemini-4-neon',
            'gemini-4-carbon',
            'gemini-3.5-flash',
        ],

        // Decisions API models: must NOT be called via :generateContent
        'decisions_only_models' => [
            'gemini-decision-1',
        ],

        'max_output_tokens' => [
            'query_understanding' => 512,
            'default' => 1024,
        ],

        // Verified Free Tier dashboard reference limits (not an SLA guarantee)
        'upstream_limits' => [
            'gemini-3.5-flash-lite' => ['rpm' => 15, 'tpm' => 250000, 'rpd' => 500],
            'gemini-3.1-flash-lite' => ['rpm' => 15, 'tpm' => 250000, 'rpd' => 500],
            'gemini-3.6-flash' => ['rpm' => 5, 'tpm' => 250000, 'rpd' => 20],
            'gemini-3.8-flash' => ['rpm' => 5, 'tpm' => 250000, 'rpd' => 20],
            'gemini-4-hydrogen' => ['rpm' => 5, 'tpm' => 250000, 'rpd' => 20],
            'gemini-4-neon' => ['rpm' => 0, 'tpm' => 0, 'rpd' => 0],
            'gemini-4-carbon' => ['rpm' => 0, 'tpm' => 0, 'rpd' => 0],
            'gemini-decision-1' => ['rpm' => 200, 'tpm' => 50000, 'rpd' => 10000],
            'gemini-embedding-001' => ['rpm' => 100, 'tpm' => 30000, 'rpd' => 1000],
            'gemini-embedding-2' => ['rpm' => 100, 'tpm' => 30000, 'rpd' => 1000],
        ],

        // Reference USD per 1M tokens for telemetry estimation only (NOT Coin pricing)
        'reference_pricing_usd_per_1m' => [
            'gemini-3.5-flash-lite' => ['input' => 0.30, 'output' => 2.50],
            'gemini-3.1-flash-lite' => ['input' => 0.25, 'output' => 1.50],
            'gemini-3.6-flash' => ['input' => 0.75, 'output' => 3.75],
            'gemini-3.8-flash' => ['input' => 0.75, 'output' => 3.75],
            'gemini-4-hydrogen' => ['input' => 1.50, 'output' => 7.50],
            'gemini-embedding-001' => ['input' => 0.15, 'output' => 0.0],
            'gemini-embedding-2' => ['input' => 0.20, 'output' => 0.0],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | BlueToon Internal Quota & Anti-Spam Policy
    |--------------------------------------------------------------------------
    |
    | Internal operational caps are intentionally lower than Google upstream
    | Free Tier limits. Search grants 2 free requests/user/day.
    |
    */
    'quota' => [
        'timezone' => env('AI_QUOTA_TIMEZONE', 'Asia/Ho_Chi_Minh'),
        'global_rpm' => [
            'gemini-3.5-flash-lite' => 10,
            'gemini-3.8-flash' => 3,
            'gemini-embedding-001' => 40,
        ],
        'global_daily_cap' => [
            'gemini-3.5-flash-lite' => 350,
            'gemini-3.8-flash' => 12,
            'gemini-embedding-001' => 700,
        ],
        'features' => [
            'search' => [
                'free_daily_limit' => (int) env('AI_SEARCH_FREE_DAILY_LIMIT', 2),
                'rpm_limit' => (int) env('AI_SEARCH_USER_RPM', 3),
                'ip_throttle_per_minute' => (int) env('AI_SEARCH_IP_THROTTLE', 20),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Coin Billing Configuration (Phase 0 Skeleton — Unconfigured by Default)
    |--------------------------------------------------------------------------
    |
    | Coin prices remain empty until explicitly approved by the project owner.
    |
    */
    'billing' => [
        'coin_prices' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Async Orchestrator & Circuit Breaker Configuration
    |--------------------------------------------------------------------------
    */
    'orchestrator' => [
        'queues' => [
            'high' => env('AI_QUEUE_HIGH', 'ai-high'),
            'default' => env('AI_QUEUE_DEFAULT', 'ai-default'),
            'low' => env('AI_QUEUE_LOW', 'ai-low'),
        ],
        'lock_wait_seconds' => (int) env('AI_ORCHESTRATOR_LOCK_WAIT', 2),
        'worker_retry_after' => (int) env('AI_QUEUE_RETRY_AFTER', 150),
        'worker_timeout' => (int) env('AI_QUEUE_WORKER_TIMEOUT', 60),
        'max_concurrent_jobs' => (int) env('AI_MAX_CONCURRENT_JOBS', 2),
        'job_pacing_delay_ms' => [
            'gemini-embedding-001' => 1500,
            'gemini-3.5-flash-lite' => 6000,
            'gemini-3.8-flash' => 20000,
        ],
        'circuit_breaker' => [
            '429_threshold' => 3,
            '503_threshold' => 5,
            'cooldown_seconds' => 120,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Data Privacy Guardrails (Free Tier vs Paid Tier)
    |--------------------------------------------------------------------------
    |
    | Free Tier prompts may be used by the provider for product improvement.
    | Never send PII, emails, private chat messages, or unauthorized VIP text.
    |
    */
    'privacy' => [
        'tier' => env('GEMINI_TIER', 'free'),
        'free_tier_allow_pii' => false,
        'free_tier_allow_private_vip' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Hybrid Search & Semantic Retrieval Configuration
    |--------------------------------------------------------------------------
    */
    'hybrid' => [
        'alpha' => (float) env('AI_HYBRID_ALPHA', 0.55),
        'threshold' => (float) env('AI_SEMANTIC_THRESHOLD', 0.35),
        'candidate_limit' => (int) env('AI_HYBRID_CANDIDATE_LIMIT', 100),
    ],

];
