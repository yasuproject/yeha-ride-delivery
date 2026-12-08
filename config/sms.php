<?php

return [
    'provider' => env('SMS_PROVIDER', 'sms_ethiopia'),

    'ethiopia' => [
        'base_url' => rtrim(env('SMS_ETHIOPIA_BASE_URL', 'https://smsethiopia.com'), '/'),
        'api_key' => env('SMS_ETHIOPIA_API_KEY', ''),
        // v2 endpoints
        'send_path' => env('SMS_ETHIOPIA_SEND_PATH', '/api/v2/sms/send'),
        'status_path_prefix' => env('SMS_ETHIOPIA_STATUS_PATH_PREFIX', '/api/v2/sms/'),
    ],
];
