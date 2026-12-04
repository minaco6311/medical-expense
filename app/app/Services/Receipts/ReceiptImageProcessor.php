<?php

namespace App\Services\Receipts;

use finfo;
use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * 領収書画像の検証と無害化（ストレージ・DB には触れない純粋な変換）。
 *
 * 受け付けるのは実データが JPEG / PNG / WebP のものだけ。クライアントが申告した MIME・拡張子・ファイル名は
 * 使わず、fileinfo + getimagesize + GD でのデコードがすべて一致したときだけ通す。
 * デコード後、EXIF の向き（反転を含む 8 通り。JPEG のほか PNG/WebP のメタデータも）を画素に反映し、
 * GD で再エンコードするため、位置情報などのメタデータは残らない。
 * 全寸版（判読用）と縮小版（一覧・詳細の表示用、JPEG）を返す。工程 7（一括下書き・OCR）からもそのまま使える。
 */
final class ReceiptImageProcessor
{
    /** MIME => [getimagesize の種別, 拡張子] */
    private const FORMATS = [
        'image/jpeg' => [IMAGETYPE_JPEG, 'jpg'],
        'image/png' => [IMAGETYPE_PNG, 'png'],
        'image/webp' => [IMAGETYPE_WEBP, 'webp'],
    ];

    private const HEIC_BRANDS = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'hevm', 'hevs', 'mif1', 'msf1'];

    private const MEMORY_HEADROOM = 16 * 1024 * 1024;

    /** デコード画像 + 回転後の画像 + 余裕で、1 画素あたり約 10 バイトを見込む。 */
    private const MEMORY_PER_PIXEL = 10;

    public function processUpload(UploadedFile $file): ProcessedImage
    {
        if (! $file->isValid()) {
            throw new InvalidReceiptImage(match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => '画像のサイズが大きすぎます（'.$this->maxBytesLabel().'まで）。',
                default => '画像を受け取れませんでした。もう一度お試しください。',
            });
        }

        $path = $file->getRealPath();
        $size = $path === false ? false : @filesize($path);
        if ($path === false || $size === false) {
            throw new InvalidReceiptImage('画像を読み込めませんでした。もう一度お試しください。');
        }
        $this->assertSize($size);

        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new InvalidReceiptImage('画像を読み込めませんでした。もう一度お試しください。');
        }

        return $this->process($bytes);
    }

    public function process(string $bytes): ProcessedImage
    {
        $this->assertSize(strlen($bytes));

        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        if ($this->isHeif($bytes, $mime)) {
            throw new InvalidReceiptImage('HEIC/HEIF 形式の画像は使えません。JPEG または PNG に変換してから、もう一度アップロードしてください（iPhone は「設定 > カメラ > フォーマット > 互換性優先」、または共有時に「最も互換性の高い形式」を選べます）。');
        }
        if (! isset(self::FORMATS[$mime])) {
            throw new InvalidReceiptImage('この形式の画像は使えません。JPEG・PNG・WebP の画像を選んでください。');
        }
        [$type, $extension] = self::FORMATS[$mime];

        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[2] !== $type) {
            throw new InvalidReceiptImage('画像として読み込めませんでした。ファイルが壊れていないか確認してください。');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width < 1 || $height < 1) {
            throw new InvalidReceiptImage('画像として読み込めませんでした。ファイルが壊れていないか確認してください。');
        }
        $maxPixels = (int) config('receipts.max_pixels');
        if ($width * $height > $maxPixels) {
            throw new InvalidReceiptImage('画像の画素数が多すぎます（'.number_format($maxPixels / 1_000_000, 0).'メガピクセルまで）。小さい画像に縮小してからアップロードしてください。');
        }

        $this->assertMemory($width * $height);

        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            throw new InvalidReceiptImage('画像として読み込めませんでした。ファイルが壊れていないか確認してください。');
        }

        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        $image = $this->applyOrientation($image, ExifOrientation::read($bytes, $mime));
        $fullWidth = imagesx($image);
        $fullHeight = imagesy($image);

        $full = $this->encode($image, $mime, (int) config('receipts.jpeg_quality'));
        $preview = $this->encodePreview($image, $fullWidth, $fullHeight);

        return new ProcessedImage($mime, $extension, $full, $preview, $fullWidth, $fullHeight);
    }

    public function maxBytesLabel(): string
    {
        $bytes = (int) config('receipts.max_bytes');

        return $bytes >= 1024 * 1024
            ? rtrim(rtrim(number_format($bytes / 1024 / 1024, 1), '0'), '.').' MiB'
            : number_format(max(1, intdiv($bytes, 1024))).' KiB';
    }

    private function assertSize(int $size): void
    {
        if ($size < 1) {
            throw new InvalidReceiptImage('空のファイルです。画像を選び直してください。');
        }
        if ($size > (int) config('receipts.max_bytes')) {
            throw new InvalidReceiptImage('画像のサイズが大きすぎます（'.$this->maxBytesLabel().'まで）。');
        }
    }

    private function isHeif(string $bytes, string $mime): bool
    {
        if (in_array($mime, ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'], true)) {
            return true;
        }

        return strlen($bytes) >= 12
            && substr($bytes, 4, 4) === 'ftyp'
            && in_array(strtolower(substr($bytes, 8, 4)), self::HEIC_BRANDS, true);
    }

    /** デコードに必要なメモリが PHP の memory_limit に収まらないときは、デコード前に断る。 */
    private function assertMemory(int $pixels): void
    {
        $limit = config('receipts.memory_limit_bytes');
        $limit = $limit === null ? self::iniBytes((string) ini_get('memory_limit')) : (int) $limit;
        if ($limit < 0) {
            return; // 無制限
        }

        $needed = $pixels * self::MEMORY_PER_PIXEL + self::MEMORY_HEADROOM;
        if ($needed > $limit - memory_get_usage(true)) {
            throw new InvalidReceiptImage('画像が大きすぎてサーバーで処理できません。小さい画像に縮小してからアップロードしてください。');
        }
    }

    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;
        $number *= match (strtolower(substr($value, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        return $number < 0 ? -1 : $number;
    }

    /**
     * EXIF の向き 1〜8 を画素に反映する（1 が補正なし）。
     * 2 左右反転 / 3 180 度 / 4 上下反転 / 5 転置 / 6 時計回り 90 度 / 7 反転して反時計回り 90 度 / 8 反時計回り 90 度。
     * GD の imagerotate は反時計回りなので、時計回り 90 度は -90。
     */
    private function applyOrientation(GdImage $image, int $orientation): GdImage
    {
        switch ($orientation) {
            case 2:
                imageflip($image, IMG_FLIP_HORIZONTAL);

                return $image;
            case 4:
                imageflip($image, IMG_FLIP_VERTICAL);

                return $image;
            case 3:
                return $this->rotate($image, 180);
            case 6:
                return $this->rotate($image, -90);
            case 8:
                return $this->rotate($image, 90);
            case 5:
                imageflip($image, IMG_FLIP_HORIZONTAL);

                return $this->rotate($image, 90);
            case 7:
                imageflip($image, IMG_FLIP_HORIZONTAL);

                return $this->rotate($image, -90);
            default:
                return $image;
        }
    }

    private function rotate(GdImage $image, int $degrees): GdImage
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);

        $rotated = imagerotate($image, $degrees, $transparent === false ? 0 : $transparent);
        if (! $rotated instanceof GdImage) {
            throw new InvalidReceiptImage('画像の向きを補正できませんでした。');
        }
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);

        return $rotated;
    }

    private function encode(GdImage $image, string $mime, int $quality): string
    {
        ob_start();
        try {
            $ok = match ($mime) {
                'image/png' => $this->savePng($image),
                'image/webp' => $this->saveWebp($image, $quality),
                default => imagejpeg($image, null, $quality),
            };
        } finally {
            $bytes = (string) ob_get_clean();
        }

        if (! $ok || $bytes === '') {
            throw new InvalidReceiptImage('画像を変換できませんでした。別の画像でお試しください。');
        }

        return $bytes;
    }

    private function savePng(GdImage $image): bool
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return imagepng($image, null, 6);
    }

    private function saveWebp(GdImage $image, int $quality): bool
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return imagewebp($image, null, $quality);
    }

    /** 縮小版は長辺 preview_edge まで（拡大しない）。透明部分は白にして JPEG にする。 */
    private function encodePreview(GdImage $image, int $width, int $height): string
    {
        $edge = max(1, (int) config('receipts.preview_edge'));
        $scale = min(1.0, $edge / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if (! $canvas instanceof GdImage) {
            throw new InvalidReceiptImage('縮小画像を作成できませんでした。');
        }
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        $quality = (int) config('receipts.preview_quality');

        ob_start();
        try {
            $ok = imagejpeg($canvas, null, $quality);
        } finally {
            $bytes = (string) ob_get_clean();
        }

        if (! $ok || $bytes === '') {
            throw new InvalidReceiptImage('縮小画像を作成できませんでした。');
        }

        return $bytes;
    }
}
