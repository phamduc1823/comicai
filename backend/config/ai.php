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
        'chatbot' => (bool) env('AI_CHATBOT_ENABLED', false),
        'post_generator' => (bool) env('AI_POST_GENERATOR_ENABLED', false),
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
            'experimental_enabled' => (bool) env('GEMINI_EXPERIMENTAL_ENABLED', true),
            'embedding' => env('GEMINI_EMBEDDING_MODEL', 'gemini-embedding-001'),
        ],

        // Explicit operation allowlist (only approved models may be invoked per purpose)
        'allowed_models' => [
            'generateContent' => [
                'gemini-3.1-flash-lite',
                'gemini-3.5-flash-lite',
                'gemini-3-flash-preview',
                'gemini-3.6-flash',
                'gemini-3.8-flash',
                'gemini-4-hydrogen',
                'gemma-4-31b-it',
                'gemma-4-26b-a4b-it',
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
            'gemini-3-flash-preview' => ['rpm' => 5, 'tpm' => 250000, 'rpd' => 20],
            'gemini-3.6-flash' => ['rpm' => 5, 'tpm' => 250000, 'rpd' => 20],
            'gemini-3.8-flash' => ['rpm' => 5, 'tpm' => 250000, 'rpd' => 20],
            'gemini-4-hydrogen' => ['rpm' => 5, 'tpm' => 250000, 'rpd' => 20],
            'gemma-4-31b-it' => ['rpm' => 30, 'tpm' => 16000, 'rpd' => 14400],
            'gemma-4-26b-a4b-it' => ['rpm' => 30, 'tpm' => 16000, 'rpd' => 14400],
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
            'gemini-3.1-flash-lite' => 10,
            'gemini-3-flash-preview' => 4,
            'gemini-3.6-flash' => 4,
            'gemini-4-hydrogen' => 4,
            'gemini-3.5-flash-lite' => 10,
            'gemini-3.8-flash' => 3,
            'gemma-4-31b-it' => 20,
            'gemma-4-26b-a4b-it' => 20,
            'gemini-embedding-001' => 40,
        ],
        'global_daily_cap' => [
            'gemini-3.1-flash-lite' => 350,
            'gemini-3-flash-preview' => 18,
            'gemini-3.6-flash' => 18,
            'gemini-4-hydrogen' => 18,
            'gemini-3.5-flash-lite' => 350,
            'gemini-3.8-flash' => 12,
            'gemma-4-31b-it' => 10000,
            'gemma-4-26b-a4b-it' => 10000,
            'gemini-embedding-001' => 700,
        ],
        'features' => [
            'search' => [
                'free_daily_limit' => (int) env('AI_SEARCH_FREE_DAILY_LIMIT', 1),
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
    | Only owner-approved prices belong here. Chatbot: 2 Coin per paid message
    | after the single free message of the day (CAI-CHATBOT-P1). Search: 5 Coin
    | per AI search after the free one (CAI-AI-ADMIN-P1). Post writer:
    | 5 Coin per generation after the free one of the day (CAI-AI-POST-P1).
    |
    */
    'billing' => [
        'coin_prices' => [
            'search' => 5,
            'chatbot' => 2,
            'post_generator' => 5,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Text Models Shared by AI Search, AI Chat and the Post Writer
    |--------------------------------------------------------------------------
    |
    | Tried in this order: when one is busy, times out or is out of quota the next is called at once.
    | Only text models with a free quota belong here; the largest daily quotas come first.
    |
    */
    'text_models' => [
        'models' => [
            'gemini-3.5-flash-lite',
            'gemini-3.1-flash-lite',
            'gemini-3-flash-preview',
            'gemini-3.6-flash',
            'gemini-3.8-flash',
            'gemini-4-hydrogen',
            'gemma-4-31b-it',
            'gemma-4-26b-a4b-it',
        ],
        // A model that just failed is moved to the back of the list for this long.
        'retry_after_seconds' => 120,
    ],

    // AI search: seconds for one model, and for the whole chain before keyword search takes over.
    'search' => [
        'timeout' => (int) env('AI_SEARCH_TIMEOUT', 5),
        'fallback_budget_seconds' => 15,
    ],

    /*
    |--------------------------------------------------------------------------
    | Chatbot Assistant (CAI-CHATBOT-P1)
    |--------------------------------------------------------------------------
    */
    'chatbot' => [
        // Seconds for one model, and for the whole chain (kept under PHP's 30s limit).
        'timeout' => (int) env('AI_CHATBOT_TIMEOUT', 8),
        'fallback_budget_seconds' => 25,
        'max_message_length' => 500,
        'max_output_tokens' => 1024,
        // Model calls per user per day that end up not billed (off-topic / no data).
        'max_unbilled_per_day' => 10,
        // A request still "processing" after this long is considered dead and refunded.
        'stale_after_seconds' => 180,
        // Minimum number of ratings before a comic enters the average-rating ranking.
        'min_ratings' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Community Post Writer (CAI-AI-POST-P1)
    |--------------------------------------------------------------------------
    */
    'post_generator' => [
        // Seconds for one model, and for the whole chain (kept under PHP's 30s limit).
        'timeout' => (int) env('AI_POST_GENERATOR_TIMEOUT', 10),
        'fallback_budget_seconds' => 25,
        'max_topic_length' => 500,
        // Allowed writing styles. Only these server-side instructions reach the system prompt.
        'styles' => [
            'natural' => ['label' => 'Tự nhiên, gần gũi', 'instruction' => 'Giọng văn tự nhiên, gần gũi như trò chuyện với bạn đọc.'],
            'friendly' => ['label' => 'Thân thiện, vui vẻ', 'instruction' => 'Giọng văn thân thiện, vui vẻ, cởi mở.'],
            'humorous' => ['label' => 'Hài hước, dí dỏm', 'instruction' => 'Giọng văn hài hước, dí dỏm, không chế giễu ai.'],
            'professional' => ['label' => 'Chuyên nghiệp', 'instruction' => 'Giọng văn chuyên nghiệp, rõ ràng, mạch lạc.'],
            'emotional' => ['label' => 'Cảm xúc, truyền cảm hứng', 'instruction' => 'Giọng văn giàu cảm xúc, truyền cảm hứng.'],
            'review' => ['label' => 'Review, chia sẻ trải nghiệm', 'instruction' => 'Viết như bài review, chia sẻ cảm nhận; không khẳng định tình tiết không được cung cấp.'],
            'promotion' => ['label' => 'Quảng bá, giới thiệu truyện', 'instruction' => 'Viết như bài giới thiệu truyện, mời mọi người đọc thử, không phóng đại.'],
        ],
        // Word limits (a Vietnamese word = one space-separated syllable).
        // Accepted margin around them: 0.1 = 10%. Set 0 to enforce the limits exactly.
        'length_tolerance' => 0.1,
        'lengths' => [
            'short' => ['label' => 'Ngắn (50–150 từ)', 'min' => 50, 'max' => 150, 'max_output_tokens' => 768],
            'medium' => ['label' => 'Vừa (150–300 từ)', 'min' => 150, 'max' => 300, 'max_output_tokens' => 1280],
            'long' => ['label' => 'Dài (300–600 từ)', 'min' => 300, 'max' => 600, 'max_output_tokens' => 2304],
        ],
        'ideas_max_output_tokens' => 1280,
        // Refusals that cost nothing (off-topic) per user per day.
        'max_unbilled_per_day' => 10,
        // A request still "processing" after this long is considered dead and refunded.
        'stale_after_seconds' => 180,
        // A generated draft is kept (encrypted) only this long, to replay a retried request.
        'result_ttl_minutes' => 60,
        // Request rows (quota and billing state, no text) are deleted after this many days.
        'request_retention_days' => 7,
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
