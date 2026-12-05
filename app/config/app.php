<?php

// Laravel 既定の config/app.php とマージされるため、変更する項目だけを定義する。
return [
    'name' => '医療費集計ノート（医療費控除用）',
    'timezone' => 'Asia/Tokyo',
    'locale' => env('APP_LOCALE', 'ja'),
    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),
    'faker_locale' => env('APP_FAKER_LOCALE', 'ja_JP'),
    'trusted_proxies' => env('TRUSTED_PROXIES'),
];
