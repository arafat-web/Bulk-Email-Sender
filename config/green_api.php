<?php

return [
    /*
     | Default base URL for GREEN-API instances. Each instance can override this
     | with its own apiUrl (e.g. https://7103.api.greenapi.com).
     */
    'default_api_url' => rtrim((string) env('GREEN_API_DEFAULT_URL', 'https://api.green-api.com'), '/'),

    /* HTTP timeout in seconds for GREEN-API requests. */
    'timeout' => (int) env('GREEN_API_TIMEOUT', 20),

    /*
     | Default anti-ban randomized delay window (seconds) between outbound sends.
     | Individual GreenApiInstance records can override min/max delay.
     */
    'min_delay_seconds' => (int) env('GREEN_API_MIN_DELAY_SECONDS', 15),
    'max_delay_seconds' => (int) env('GREEN_API_MAX_DELAY_SECONDS', 45),

    /* Default daily message cap per instance (0 = unlimited unless set on instance). */
    'default_daily_limit' => (int) env('GREEN_API_DEFAULT_DAILY_LIMIT', 100),

    /*
     | Optional default country calling code (digits only, e.g. '880' or '1') used
     | when normalizing local phone numbers that omit the country prefix.
     */
    'default_country_code' => preg_replace('/\D+/', '', (string) env('GREEN_API_DEFAULT_COUNTRY_CODE', '')),

    /* Maximum notifications pulled per instance on each poll run. */
    'poll_max_per_run' => (int) env('GREEN_API_POLL_MAX', 50),

    /* Optional global fallback webhook secret (instances generate their own secret by default). */
    'webhook_secret' => env('GREEN_API_WEBHOOK_SECRET'),

    /* Supported unified channels in GREEN-API. */
    'channels' => [
        'whatsapp' => 'WhatsApp',
        'telegram' => 'Telegram',
        'max' => 'MAX Messenger',
    ],
];
