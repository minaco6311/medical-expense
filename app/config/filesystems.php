<?php

// disks は Laravel 既定の local / public / s3 とマージされる。
// 医療関連ファイルは常に "private" ディスクを使い、公開 URL を発行しない。
// 保存先は .env の FILESYSTEM_DISK だけで切り替える（手元は local、本番は s3）。
// S3 の認証は EC2 の IAM ロール（インスタンスプロファイル）を使い、アクセスキーは .env に書かない。
$privateDisk = env('FILESYSTEM_DISK', 'local');

return [
    'default' => $privateDisk === 's3' ? 's3' : 'local',

    'disks' => [
        'private' => $privateDisk === 's3'
            ? [
                'driver' => 's3',
                // キーを設定しない場合、AWS SDK は既定の認証チェーン（IAM ロール）を使う。
                'key' => env('AWS_ACCESS_KEY_ID'),
                'secret' => env('AWS_SECRET_ACCESS_KEY'),
                'region' => env('AWS_DEFAULT_REGION') ?: 'ap-northeast-1',
                'bucket' => env('AWS_BUCKET'),
                'endpoint' => env('AWS_ENDPOINT'),
                'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
                'root' => env('PRIVATE_STORAGE_PREFIX', 'private'),
                'visibility' => 'private',
                // バケットの既定暗号化に加え、書き込みごとに SSE-S3 を明示する。
                'options' => ['ServerSideEncryption' => 'AES256'],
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
