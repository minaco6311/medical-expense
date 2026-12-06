<?php

// 領収書画像の上限。初期値は 10 MiB / 40 メガピクセル。env で変更できる。
return [
    'disk' => 'private',

    // S3 のとき、認可・所有者確認の後に発行する署名付き URL の有効期間（秒）。短くして URL の再利用を防ぐ。
    'signed_url_ttl' => max(10, min(300, (int) env('RECEIPT_URL_TTL', 60))),

    'max_bytes' => (int) env('RECEIPT_MAX_BYTES', 10 * 1024 * 1024),

    'max_pixels' => (int) env('RECEIPT_MAX_PIXELS', 40_000_000),

    // 表示用の縮小版の長辺（ピクセル）。これより小さい画像は拡大しない。
    'preview_edge' => (int) env('RECEIPT_PREVIEW_EDGE', 1280),

    'jpeg_quality' => 90,
    'preview_quality' => 82,

    // null のとき PHP の memory_limit を使う。テストや特殊環境で上書きする。
    'memory_limit_bytes' => null,

    // 一度にまとめて登録できる画像の上限（1 画像 1 下書き）。
    'batch_max' => (int) env('RECEIPT_BATCH_MAX', 10),

    // OCR（専用 Docker の ImageMagick / Tesseract）。コマンドはすべて argv 配列で実行し、利用者の入力は渡さない。
    'ocr' => [
        // prlimit は空文字のときだけ使わない（テスト用）。設定されていて実行できないときは OCR を失敗にする。
        'prlimit' => env('OCR_PRLIMIT', '/usr/bin/prlimit'),
        'convert' => env('OCR_CONVERT', '/usr/bin/convert'),
        'tesseract' => env('OCR_TESSERACT', '/usr/bin/tesseract'),
        'languages' => env('OCR_LANGUAGES', 'jpn+eng'),
        'psm' => (int) env('OCR_PSM', 6),
        'high_accuracy_models' => env('OCR_HIGH_ACCURACY_MODELS', '/usr/local/share/tessdata-best'),

        // 1 コマンドごとの制限（秒・バイト）。
        'convert_timeout' => (int) env('OCR_CONVERT_TIMEOUT', 30),
        'tesseract_timeout' => (int) env('OCR_TESSERACT_TIMEOUT', 60),
        'cpu_seconds' => (int) env('OCR_CPU_SECONDS', 60),
        'address_space' => (int) env('OCR_ADDRESS_SPACE', 2 * 1024 ** 3),
        'file_size' => (int) env('OCR_FILE_SIZE', 256 * 1024 ** 2),
        'max_output_bytes' => 262_144,

        // 一時ファイルの置き場（null は sys_get_temp_dir()）。ここに 0700 の専用ディレクトリを作って使い、終了時に削除する。
        'temp_root' => null,

        // processing のまま止まった作業を回復するまでの秒数と、自動で引き継ぐ回数の上限。
        'stale_after' => (int) env('OCR_STALE_AFTER', 300),
        'max_attempts' => 3,
    ],
];
