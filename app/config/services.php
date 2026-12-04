<?php

return [
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),

        // カンマ区切りのメールアドレス。空の場合は Google ログインを拒否する。
        'allowed_emails' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('GOOGLE_ALLOWED_EMAILS', '')),
        ))),

        'authorize_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
        'token_url' => 'https://oauth2.googleapis.com/token',
        'userinfo_url' => 'https://openidconnect.googleapis.com/v1/userinfo',

        // OAuth state の有効期限（秒）と HTTP タイムアウト（秒）。
        'state_ttl' => 600,
        'timeout' => 10,
    ],
];
