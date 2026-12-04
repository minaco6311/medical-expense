<?php

// guards / providers は Laravel 既定（web セッションガード + App\Models\User）を利用する。
return [
    'demo' => [
        // local / testing 環境で MEDICAL_DEMO_AUTH=true を明示した場合のみ有効。
        'enabled' => env('MEDICAL_DEMO_AUTH', false) === true,
    ],
];
