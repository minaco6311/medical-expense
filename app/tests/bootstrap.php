<?php

// Compose injects settings into the CLI process and PHP copies those into
// $_SERVER. Override all sources before Laravel or a test resolves its database.
$testingEnvironment = [
    'APP_ENV' => 'testing',
    'APP_KEY' => 'testing-only-key-0123456789abcde',
    'APP_CONFIG_CACHE' => sys_get_temp_dir().'/medical-expense-testing-config-unused.php',
    'APP_DEBUG' => 'false',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'DB_URL' => '',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'SESSION_SECURE_COOKIE' => 'false',
    'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array',
    'LOG_CHANNEL' => 'null',
    'MEDICAL_DEMO_AUTH' => 'false',
    'GOOGLE_CLIENT_ID' => '',
    'GOOGLE_CLIENT_SECRET' => '',
    'GOOGLE_REDIRECT_URI' => '',
    'GOOGLE_ALLOWED_EMAILS' => '',
    'PRIVATE_STORAGE_DISK' => 'local',
    'TRUSTED_PROXIES' => '',
];

foreach ($testingEnvironment as $key => $value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
    putenv($key.'='.$value);
}

require dirname(__DIR__).'/vendor/autoload.php';
