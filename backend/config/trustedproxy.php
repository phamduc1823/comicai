<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Reverse Proxies (Phase 0.7 Guest Security)
    |--------------------------------------------------------------------------
    |
    | Only explicitly configured proxy IPs/CIDRs are trusted. Blanket
    | wildcards (* / **) are rejected by default so clients cannot spoof
    | X-Forwarded-For headers to bypass Guest AI quota or IP throttling.
    |
    */

    'proxies' => (static function (): array {
        $raw = trim((string) env('TRUSTED_PROXIES', ''));
        if ($raw === '' || $raw === '*' || $raw === '**') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $ip): bool => $ip !== '' && $ip !== '*' && $ip !== '**'
        ));
    })(),

];
