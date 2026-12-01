<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Welcome Bonus
    |--------------------------------------------------------------------------
    |
    | Default coin amount and status credited to a newly registered user account.
    |
    */
    'welcome_bonus' => (int) env('VIP_WELCOME_BONUS', 50),
    'welcome_bonus_enabled' => (bool) env('VIP_WELCOME_BONUS_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Demo Faucet Settings (Deprecated / Disabled)
    |--------------------------------------------------------------------------
    |
    | Daily free faucet coins have been deprecated and disabled.
    |
    */
    'faucet' => [
        'enabled' => (bool) env('VIP_FAUCET_ENABLED', false),
        'amount' => (int) env('VIP_FAUCET_AMOUNT', 100),
        'daily_limit' => (int) env('VIP_FAUCET_DAILY_LIMIT', 0),
    ],

    /*
    |--------------------------------------------------------------------------
    | VIP Pricing Limits
    |--------------------------------------------------------------------------
    |
    | Defines allowable range of coins required to unlock a VIP chapter.
    |
    */
    'pricing' => [
        'min_price' => 5,
        'max_price' => 50,
        'default_price' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Comic VIP Pricing Range (Package CAI-COMIC-VIP-COIN-02)
    |--------------------------------------------------------------------------
    |
    | Allowable range of coins for whole comic purchase.
    |
    */
    'comic_pricing' => [
        'min_price' => (int) env('VIP_COMIC_MIN_PRICE', 10),
        'max_price' => (int) env('VIP_COMIC_MAX_PRICE', 500),
        'default_price' => (int) env('VIP_COMIC_DEFAULT_PRICE', 50),
    ],

    /*
    |--------------------------------------------------------------------------
    | Revenue Share Configuration (Basis Points)
    |--------------------------------------------------------------------------
    |
    | Revenue distribution between Creator and Platform:
    | Creator 70% = 7000 basis points.
    | Denominator = 10000 basis points.
    |
    */
    'revenue_share' => [
        'creator_share_rate' => (int) env('VIP_CREATOR_REVENUE_SHARE', 7000), // 7000 basis points = 70%
        'denominator' => 10000,
    ],
];
