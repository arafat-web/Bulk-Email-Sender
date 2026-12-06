<?php

return [
    /*
     | Per-minute SMTP send ceiling for the `smtp-account` rate limiter.
     | Host cap is 400/hour (~6.6/min); 6/min => 360/hour stays safely under.
     | Read via config() (NOT env()) so it survives `php artisan config:cache`.
     */
    'rate_per_minute' => (int) env('SMTP_RATE_PER_MINUTE', 6),

    /* Seconds a single send may block before failing (guards dead SMTP). */
    'mail_timeout' => (int) env('MAIL_TIMEOUT', 30),

    /* Worker --max-time per cron tick (seconds, must be < 60). */
    'worker_max_time' => (int) env('QUEUE_WORKER_MAX_TIME', 55),

    /* Trusted proxies for TrustProxies middleware (config:cache safe). */
    'trusted_proxies' => env('TRUSTED_PROXIES', '*'),

    /* Email verification (syntax, disposable, DNS/MX, optional SMTP RCPT TO). */
    'verify_dns_mx' => (bool) env('EMAIL_VERIFY_DNS_MX', true),
    'block_disposable_emails' => (bool) env('EMAIL_BLOCK_DISPOSABLE', true),
    'smtp_verify_timeout' => (int) env('EMAIL_SMTP_VERIFY_TIMEOUT', 5),
    'smtp_verify_from' => env('EMAIL_SMTP_VERIFY_FROM', null),

    /* Engagement tracking (1x1 open pixel & wrapped click links). */
    'track_opens' => (bool) env('EMAIL_TRACK_OPENS', true),
    'track_clicks' => (bool) env('EMAIL_TRACK_CLICKS', true),
];
