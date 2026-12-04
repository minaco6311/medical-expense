<?php

// 領収書画像の上限。初期値は 10 MiB / 40 メガピクセル。env で変更できる。
return [
    'disk' => 'private',

    'max_bytes' => (int) env('RECEIPT_MAX_BYTES', 10 * 1024 * 1024),

    'max_pixels' => (int) env('RECEIPT_MAX_PIXELS', 40_000_000),

    // 表示用の縮小版の長辺（ピクセル）。これより小さい画像は拡大しない。
    'preview_edge' => (int) env('RECEIPT_PREVIEW_EDGE', 1280),

    'jpeg_quality' => 90,
    'preview_quality' => 82,

    // null のとき PHP の memory_limit を使う。テストや特殊環境で上書きする。
    'memory_limit_bytes' => null,
];
