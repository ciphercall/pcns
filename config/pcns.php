<?php

return [
    'admin_hash' => env('PCNS_ADMIN_HASH'),
    'allow_http_origins' => (bool) env('PCNS_ALLOW_HTTP_ORIGINS', false),
    'reverb' => [
        'id' => env('REVERB_APP_ID'),
        'key' => env('REVERB_APP_KEY'),
        'secret' => env('REVERB_APP_SECRET'),
        'url' => env('REVERB_URL'),
    ],
];
