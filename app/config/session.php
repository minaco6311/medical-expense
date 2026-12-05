<?php

// Laravel 既定の config/session.php とマージされる。
return [
    'cookie' => 'medical_expense_session',
    'encrypt' => true,
    'secure' => env('SESSION_SECURE_COOKIE', env('APP_ENV', 'production') === 'production'),
    'http_only' => true,
    // Google からのトップレベル GET コールバックでセッションを維持するため lax。
    'same_site' => 'lax',
];
