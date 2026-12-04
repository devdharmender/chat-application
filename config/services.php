<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'chat' => [
        // port for `php artisan chat:serve`
        'ws_port' => (int) env('CHAT_WS_PORT', 8080),

        // full URL the browser connects to; leave empty to use ws(s)://<current host>:<ws_port>
        'ws_url' => env('CHAT_WS_URL'),

        // WebRTC servers. STUN works on the same network / simple NATs.
        // Calls between different networks (mobile data, office firewalls) also need a TURN server.
        'ice_servers' => array_values(array_filter([
            ['urls' => env('CHAT_STUN_URL', 'stun:stun.l.google.com:19302')],
            env('CHAT_TURN_URL') ? [
                'urls' => env('CHAT_TURN_URL'),
                'username' => env('CHAT_TURN_USERNAME'),
                'credential' => env('CHAT_TURN_CREDENTIAL'),
            ] : null,
        ])),
    ],

];
