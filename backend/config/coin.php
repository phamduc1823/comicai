<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Coin Exchange Rate
    |--------------------------------------------------------------------------
    |
    | 1 Coin = 1,000 VNĐ
    |
    */
    'rate' => 1000,
    'currency' => 'VND',

    /*
    |--------------------------------------------------------------------------
    | Standard Top-up Packages
    |--------------------------------------------------------------------------
    |
    | Fixed packages offered to users for purchasing coins.
    |
    */
    'packages' => [
        [
            'id' => 'pkg_10',
            'coins' => 10,
            'original_price' => 10000,
            'discount_percent' => 0,
            'final_price' => 10000,
            'badge' => null,
        ],
        [
            'id' => 'pkg_20',
            'coins' => 20,
            'original_price' => 20000,
            'discount_percent' => 0,
            'final_price' => 20000,
            'badge' => null,
        ],
        [
            'id' => 'pkg_50',
            'coins' => 50,
            'original_price' => 50000,
            'discount_percent' => 0,
            'final_price' => 50000,
            'badge' => null,
        ],
        [
            'id' => 'pkg_100',
            'coins' => 100,
            'original_price' => 100000,
            'discount_percent' => 5,
            'final_price' => 95000,
            'badge' => 'Tiết kiệm 5%',
        ],
        [
            'id' => 'pkg_200',
            'coins' => 200,
            'original_price' => 200000,
            'discount_percent' => 5,
            'final_price' => 190000,
            'badge' => 'Phổ biến nhất',
        ],
        [
            'id' => 'pkg_500',
            'coins' => 500,
            'original_price' => 500000,
            'discount_percent' => 10,
            'final_price' => 450000,
            'badge' => 'Ưu đãi 10%',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Creator Withdrawal Configuration
    |--------------------------------------------------------------------------
    |
    | Uses coin.rate (1 Coin = 1,000 VND) for VND <-> Coin conversion.
    |
    */
    'withdrawal' => [
        'min_vnd' => (int) env('CREATOR_WITHDRAWAL_MIN_VND', 50000),
        'quick_amounts_vnd' => [50000, 100000, 200000, 500000],
        'fee_vnd' => 0,
        'max_pending_requests' => 3,
        'max_bank_accounts' => 5,
        'qr_max_kb' => 2048,
    ],
];
