<?php

namespace App\Services\Backup;

use finfo;

/**
 * 復元する画像の軽い検査（デコードはせずヘッダーだけ）。申告された MIME・寸法が実データと一致し、
 * 上限の範囲内であること。縮小版は JPEG のみ。
 */
final class BackupImages
{
    private const TYPES = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];

    /** @param array<string, mixed> $receipt BackupPayload 検証済みの領収書 */
    public static function inspectFull(string $bytes, array $receipt): void
    {
        $info = self::header($bytes, (string) $receipt['mime']);

        if ($info[0] !== $receipt['width'] || $info[1] !== $receipt['height']) {
            throw BackupException::invalid();
        }
    }

    public static function inspectPreview(string $bytes): void
    {
        self::header($bytes, 'image/jpeg');
    }

    /** @return array{0: int, 1: int} */
    private static function header(string $bytes, string $mime): array
    {
        if ($bytes === '' || strlen($bytes) > (int) config('receipts.max_bytes')
            || ! isset(self::TYPES[$mime])
            || (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mime) {
            throw BackupException::invalid();
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[2] !== self::TYPES[$mime] || $info[0] < 1 || $info[1] < 1
            || $info[0] * $info[1] > (int) config('receipts.max_pixels')) {
            throw BackupException::invalid();
        }

        return [(int) $info[0], (int) $info[1]];
    }
}
