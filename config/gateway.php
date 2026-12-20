<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Heartbeat & Telemetry Intervals
    |--------------------------------------------------------------------------
    */
    'heartbeat_interval_seconds' => (int) env('GATEWAY_HEARTBEAT_INTERVAL', 15),
    'offline_after_seconds' => (int) env('GATEWAY_OFFLINE_AFTER_SECONDS', 90),

    /*
    |--------------------------------------------------------------------------
    | S2S HMAC Signature Verification
    |--------------------------------------------------------------------------
    */
    'signature_skew_seconds' => (int) env('GATEWAY_SIGNATURE_SKEW_SECONDS', 60),
    'nonce_ttl_seconds' => (int) env('GATEWAY_NONCE_TTL_SECONDS', 180),
    'registration_token_ttl_minutes' => (int) env('GATEWAY_REGISTRATION_TOKEN_TTL_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | Signed Token TTLs (seconds)
    |--------------------------------------------------------------------------
    */
    'download_token_ttl_seconds' => (int) env('GATEWAY_DOWNLOAD_TOKEN_TTL', 900),
    'subtitle_token_ttl_seconds' => (int) env('GATEWAY_SUBTITLE_TOKEN_TTL', 900),
    'zip_token_ttl_seconds' => (int) env('GATEWAY_ZIP_TOKEN_TTL', 1800),
    'convert_token_ttl_seconds' => (int) env('GATEWAY_CONVERT_TOKEN_TTL', 14400),
    'upload_token_ttl_seconds' => (int) env('GATEWAY_UPLOAD_TOKEN_TTL', 3600),
    'bind_token_ip' => (bool) env('GATEWAY_BIND_TOKEN_IP', false),

    /*
    |--------------------------------------------------------------------------
    | Outbound HTTP Client Defaults
    |--------------------------------------------------------------------------
    */
    'connect_timeout_seconds' => (int) env('GATEWAY_CONNECT_TIMEOUT', 5),
    'request_timeout_seconds' => (int) env('GATEWAY_REQUEST_TIMEOUT', 20),

    /*
    |--------------------------------------------------------------------------
    | Default Alert Thresholds
    |--------------------------------------------------------------------------
    */
    'default_alert_thresholds' => [
        'cpu_percent' => 90,
        'ram_percent' => 90,
        'disk_percent' => 90,
        'offline_seconds' => 90,
        'error_rate_percent' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies (used in bootstrap/app.php)
    |--------------------------------------------------------------------------
    */
    'trusted_proxies' => env('TRUSTED_PROXIES'),
];
