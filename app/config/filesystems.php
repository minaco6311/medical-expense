<?php

// disks は Laravel 既定の local / public / s3 とマージされる。
// 医療関連ファイルは常に "private" ディスクを使い、公開 URL を発行しない。
return [
    'disks' => [
        'private' => env('PRIVATE_STORAGE_DISK', 'local') === 's3'
            ? [
                'driver' => 's3',
                'key' => env('AWS_ACCESS_KEY_ID'),
                'secret' => env('AWS_SECRET_ACCESS_KEY'),
                'region' => env('AWS_DEFAULT_REGION'),
                'bucket' => env('AWS_BUCKET'),
                'endpoint' => env('AWS_ENDPOINT'),
                'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
                'root' => env('PRIVATE_STORAGE_PREFIX', 'private'),
                'visibility' => 'private',
                'throw' => true,
                'report' => false,
            ]
            : [
                'driver' => 'local',
                'root' => storage_path('app/private'),
                'visibility' => 'private',
                'serve' => false,
                'throw' => true,
                'report' => false,
            ],
    ],
];
