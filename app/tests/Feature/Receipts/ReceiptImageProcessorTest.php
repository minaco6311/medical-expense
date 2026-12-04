<?php

namespace Tests\Feature\Receipts;

use App\Services\Receipts\InvalidReceiptImage;
use finfo;
use PHPUnit\Framework\Attributes\DataProvider;

/** 検証（実データの形式・容量・画素数・メモリ）と無害化（向き補正・メタデータ除去・縮小）。 */
class ReceiptImageProcessorTest extends ReceiptTestCase
{
    private function mimeOf(string $bytes): string
    {
        return (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    }

    private function assertRejected(string $bytes, string $messagePart): void
    {
        try {
            $this->processor()->process($bytes);
            $this->fail('受け付けてはいけない画像');
        } catch (InvalidReceiptImage $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage());
        }
    }

    // ---- 形式 --------------------------------------------------------------------------------

    #[DataProvider('formats')]
    public function test_accepts_jpeg_png_and_webp(string $format, string $mime, string $extension): void
    {
        $result = $this->processor()->process($this->image($format, 120, 60));

        $this->assertSame($mime, $result->mime);
        $this->assertSame($extension, $result->extension);
        $this->assertSame($mime, $this->mimeOf($result->fullBytes), '全寸版は同じ形式で再エンコードされる');
        $this->assertSame('image/jpeg', $this->mimeOf($result->previewBytes));
        $this->assertSame([120, 60], [$result->width, $result->height]);
        $this->assertSame([120, 60], array_slice(getimagesizefromstring($result->fullBytes), 0, 2));
        $this->assertSame(strlen($result->fullBytes), $result->size());
        $this->assertSame(hash('sha256', $result->fullBytes), $result->hash());
    }

    /** @return array<string, array{string, string, string}> */
    public static function formats(): array
    {
        return [
            'jpeg' => ['jpeg', 'image/jpeg', 'jpg'],
            'png' => ['png', 'image/png', 'png'],
            'webp' => ['webp', 'image/webp', 'webp'],
        ];
    }

    public function test_client_name_and_type_are_ignored_for_uploads(): void
    {
        // 拡張子 .php・名前に ../ を含む PNG でも、実データで判定し、結果は PNG。
        $result = $this->processor()->processUpload($this->upload($this->image('png'), '../../shell.php'));

        $this->assertSame('image/png', $result->mime);
        $this->assertSame('png', $result->extension);
    }

    public function test_rejects_other_formats_and_fake_images(): void
    {
        $this->assertRejected($this->image('gif'), 'JPEG・PNG・WebP');
        $this->assertRejected('<?php echo 1;', 'JPEG・PNG・WebP');
        $this->assertRejected('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'JPEG・PNG・WebP');
        $this->assertRejected("%PDF-1.4\n%synthetic", 'JPEG・PNG・WebP');

        // 先頭だけ JPEG に見えるが中身が壊れている（fileinfo は通るが、サイズ取得・デコードで落ちる）。
        $this->assertRejected("\xFF\xD8\xFF\xE0garbage-not-a-real-jpeg", '画像');
        // 正しい PNG の途中までしかない（切り詰め）。
        $this->assertRejected(substr($this->image('png'), 0, 60), '画像として読み込めません');
    }

    public function test_heic_gets_conversion_guidance(): void
    {
        $heic = "\0\0\0\x18ftypheic\0\0\0\0mif1heic".str_repeat("\0", 32);

        $this->assertRejected($heic, 'HEIC/HEIF');
        $this->assertRejected(str_replace('heic', 'mif1', $heic), 'JPEG または PNG に変換');
    }

    public function test_rejects_empty_input(): void
    {
        $this->assertRejected('', '空のファイル');
    }

    // ---- 容量・画素数・メモリ ----------------------------------------------------------------

    public function test_rejects_files_over_the_byte_limit(): void
    {
        $bytes = $this->image('png');
        config(['receipts.max_bytes' => strlen($bytes) - 1]);
        $this->assertRejected($bytes, '大きすぎます');

        config(['receipts.max_bytes' => strlen($bytes)]);
        $this->assertSame('image/png', $this->processor()->process($bytes)->mime, '上限ちょうどは受け付ける');
    }

    public function test_upload_size_is_checked_on_the_real_file(): void
    {
        config(['receipts.max_bytes' => 100]);

        $this->expectException(InvalidReceiptImage::class);
        $this->processor()->processUpload($this->upload($this->image('jpeg')));
    }

    public function test_rejects_images_over_the_pixel_limit(): void
    {
        config(['receipts.max_pixels' => 80 * 40 - 1]);
        $this->assertRejected($this->image('jpeg', 80, 40), '画素数');

        config(['receipts.max_pixels' => 80 * 40]);
        $this->assertSame(80, $this->processor()->process($this->image('jpeg', 80, 40))->width, '上限ちょうどは受け付ける');
    }

    public function test_default_limits_are_10_mib_and_40_megapixels(): void
    {
        $this->assertSame(10 * 1024 * 1024, config('receipts.max_bytes'));
        $this->assertSame(40_000_000, config('receipts.max_pixels'));
    }

    public function test_pixel_limit_is_checked_from_the_header_before_decoding(): void
    {
        // 20000×20000（4 億画素）を名乗る PNG ヘッダだけ。デコードしようとすればメモリを使い果たす。
        $ihdr = pack('NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0);
        $bomb = "\x89PNG\r\n\x1A\n".$this->pngChunk('IHDR', $ihdr).$this->pngChunk('IEND', '');

        $this->assertRejected($bomb, '画素数');
    }

    public function test_rejects_images_that_do_not_fit_in_php_memory(): void
    {
        config(['receipts.memory_limit_bytes' => 1024 * 1024]);

        $this->assertRejected($this->image('jpeg'), 'サーバーで処理できません');
    }

    public function test_unlimited_memory_is_allowed_and_ini_values_are_parsed(): void
    {
        config(['receipts.memory_limit_bytes' => -1]);
        $this->assertSame(80, $this->processor()->process($this->image('jpeg'))->width);

        $this->assertSame(-1, $this->processor()::iniBytes('-1'));
        $this->assertSame(128 * 1024 * 1024, $this->processor()::iniBytes('128M'));
        $this->assertSame(1024 ** 3, $this->processor()::iniBytes('1G'));
        $this->assertSame(512 * 1024, $this->processor()::iniBytes('512k'));
    }

    // ---- 向き（EXIF） -----------------------------------------------------------------------

    /**
     * 40×20 ではなく 80×40 の 4 象限画像（左上=赤 右上=緑 左下=青 右下=黄）を各向きで補正した結果。
     *
     * @return array<string, array{string, int, array<int, string>, bool}>
     */
    public static function orientations(): array
    {
        $expected = [
            1 => ['RED', 'GREEN', 'BLUE', 'YELLOW'],
            2 => ['GREEN', 'RED', 'YELLOW', 'BLUE'],
            3 => ['YELLOW', 'BLUE', 'GREEN', 'RED'],
            4 => ['BLUE', 'YELLOW', 'RED', 'GREEN'],
            5 => ['RED', 'BLUE', 'GREEN', 'YELLOW'],
            6 => ['BLUE', 'RED', 'YELLOW', 'GREEN'],
            7 => ['YELLOW', 'GREEN', 'BLUE', 'RED'],
            8 => ['GREEN', 'YELLOW', 'RED', 'BLUE'],
        ];

        $cases = [];
        foreach (['jpeg', 'png', 'webp'] as $format) {
            foreach ($expected as $orientation => $quadrants) {
                $cases["$format orientation $orientation"] = [$format, $orientation, $quadrants, $orientation % 2 === 0];
            }
        }

        return $cases;
    }

    /** @param  array<int, string>  $expected */
    #[DataProvider('orientations')]
    public function test_exif_orientation_is_applied_including_mirrored_ones(string $format, int $orientation, array $expected, bool $little): void
    {
        $plain = $this->image($format, 80, 40);
        $tiff = $this->exifTiff($orientation, $little);
        $source = match ($format) {
            'jpeg' => $this->jpegWithExif($plain, $tiff),
            'png' => $this->pngWithExif($plain, $tiff),
            'webp' => $this->webpWithExif($plain, $tiff, 80, 40),
        };

        $result = $this->processor()->process($source);

        $swapped = in_array($orientation, [5, 6, 7, 8], true);
        $this->assertSame($swapped ? [40, 80] : [80, 40], [$result->width, $result->height]);
        $this->assertSame($expected, $this->quadrants($result->fullBytes), '全寸版');
        $this->assertSame($expected, $this->quadrants($result->previewBytes), '縮小版も同じ向き');
        $this->assertSame($swapped ? [40, 80] : [80, 40], array_slice(getimagesizefromstring($result->fullBytes), 0, 2));
    }

    public function test_invalid_orientation_metadata_is_ignored(): void
    {
        $plain = $this->image('jpeg', 80, 40);

        foreach ([$this->exifTiff(9), $this->exifTiff(0), substr($this->exifTiff(6), 0, 12), 'not-a-tiff-block'] as $tiff) {
            $result = $this->processor()->process($this->jpegWithExif($plain, $tiff));
            $this->assertSame([80, 40], [$result->width, $result->height]);
            $this->assertSame(['RED', 'GREEN', 'BLUE', 'YELLOW'], $this->quadrants($result->fullBytes));
        }
    }

    // ---- メタデータ除去・縮小 ----------------------------------------------------------------

    public function test_metadata_is_removed_by_reencoding(): void
    {
        $marker = 'SYNTHETIC-GPS-MARKER-35.0N-139.0E';
        $tiff = $this->exifTiff(1, true, $marker);

        $sources = [
            'jpeg' => $this->jpegWithExif($this->image('jpeg'), $tiff, $marker),
            'png' => $this->pngWithExif($this->image('png'), $tiff, $marker),
            'webp' => $this->webpWithExif($this->image('webp'), $tiff, 80, 40),
        ];

        foreach ($sources as $format => $source) {
            $this->assertStringContainsString($marker, $source, "$format: 前提（入力にはメタデータがある）");

            $result = $this->processor()->process($source);

            foreach ([$result->fullBytes, $result->previewBytes] as $output) {
                $this->assertStringNotContainsString($marker, $output, $format);
                $this->assertStringNotContainsString("Exif\0\0", $output, $format);
                $this->assertStringNotContainsString('eXIf', $output, $format);
                $this->assertStringNotContainsString('EXIF', $output, $format);
                $this->assertStringNotContainsString('tEXt', $output, $format);
            }
        }
    }

    public function test_preview_is_downscaled_but_full_size_is_kept(): void
    {
        config(['receipts.preview_edge' => 100]);

        $result = $this->processor()->process($this->image('jpeg', 400, 200));

        $this->assertSame([400, 200], [$result->width, $result->height]);
        $this->assertSame([400, 200], array_slice(getimagesizefromstring($result->fullBytes), 0, 2));
        $this->assertSame([100, 50], array_slice(getimagesizefromstring($result->previewBytes), 0, 2));
    }

    public function test_preview_is_not_upscaled(): void
    {
        config(['receipts.preview_edge' => 1000]);

        $result = $this->processor()->process($this->image('png', 80, 40));

        $this->assertSame([80, 40], array_slice(getimagesizefromstring($result->previewBytes), 0, 2));
    }

    public function test_transparent_png_keeps_alpha_in_full_and_is_flattened_on_white_in_preview(): void
    {
        $im = imagecreatetruecolor(20, 20);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, (int) imagecolorallocatealpha($im, 0, 0, 0, 127));

        $result = $this->processor()->process($this->encodeGd($im, 'png'));

        $full = imagecreatefromstring($result->fullBytes);
        $this->assertGreaterThanOrEqual(100, (imagecolorat($full, 5, 5) >> 24) & 0x7F, '全寸版の透明は保たれる');

        $preview = imagecreatefromstring($result->previewBytes);
        $c = imagecolorat($preview, 5, 5);
        foreach ([($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF] as $channel) {
            $this->assertGreaterThan(235, $channel, '縮小版は白地');
        }
    }

    public function test_palette_png_is_accepted(): void
    {
        $im = imagecreate(30, 20);
        imagecolorallocate($im, 255, 255, 255);
        imagefilledrectangle($im, 0, 0, 10, 10, (int) imagecolorallocate($im, 200, 0, 0));

        $result = $this->processor()->process($this->encodeGd($im, 'png'));

        $this->assertSame('image/png', $result->mime);
        $this->assertSame([30, 20], [$result->width, $result->height]);
    }
}
