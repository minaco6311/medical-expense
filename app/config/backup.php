<?php

// 暗号化バックアップ／復元の上限。復元はすべて「アップロードされた ZIP を読むだけ」で、任意パスへは展開しない。
return [
    // アップロードできる ZIP の大きさ（暗号化後）。
    'max_archive_bytes' => (int) env('BACKUP_MAX_ARCHIVE_BYTES', 256 * 1024 * 1024),

    // ZIP のエントリ数（manifest + data + 画像 2 枚 × 件数）。
    'max_entries' => (int) env('BACKUP_MAX_ENTRIES', 4002),

    // manifest.json / data.json の展開後の上限。
    'max_manifest_bytes' => 4 * 1024 * 1024,
    'max_data_bytes' => (int) env('BACKUP_MAX_DATA_BYTES', 32 * 1024 * 1024),

    // 1 回の検証・読み出しで実際に読むバイト数の合計（宣言サイズではなく実読出しで数える）。
    'max_total_bytes' => (int) env('BACKUP_MAX_TOTAL_BYTES', 512 * 1024 * 1024),

    // 展開後 / 圧縮後 の比率の上限（64 KiB を超えるエントリにだけ適用）。
    'max_ratio' => 100,

    // 1 つの種類あたりの行数の上限。
    'max_records' => 20000,

    // バックアップ用パスワードの最小文字数（作成時のみ。復元は何文字でも受け付ける）。
    'min_password_length' => 12,

    // 検証後、同じ画面から実行できる期間（秒）。この間だけ暗号化済みのファイルを private ストレージに置く。
    'preview_ttl' => (int) env('BACKUP_PREVIEW_TTL', 900),

    // 一時ディレクトリの置き場（null は sys_get_temp_dir()）。0700 の専用ディレクトリを作り、終了時に削除する。
    'temp_root' => null,
];
