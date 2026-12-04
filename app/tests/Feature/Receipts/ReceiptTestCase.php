<?php

namespace Tests\Feature\Receipts;

use App\Models\MedicalExpense;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Receipts\ProcessedImage;
use App\Services\Receipts\ReceiptImageProcessor;
use App\Services\Receipts\ReceiptService;
use GdImage;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Expenses\ExpenseTestCase;

/**
 * 領収書画像テストの共通基盤。private ディスクは本物の local ドライバのまま、
 * このテスト専用の一時フォルダ（実プロジェクトの storage ではない）に向ける。画像はすべて合成。
 */
abstract class ReceiptTestCase extends ExpenseTestCase
{
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/medical-receipts-test-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);

        $this->assertNotSame(storage_path('app/private'), $this->root);
        config(['filesystems.disks.private.root' => $this->root]);
        Storage::forgetDisk('private');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
        Storage::forgetDisk('private');

        parent::tearDown();
    }

    protected function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk('private');
    }

    /** @return list<string> ディスク上の全ファイル */
    protected function files(): array
    {
        return $this->disk()->allFiles();
    }

    protected function processor(): ReceiptImageProcessor
    {
        return app(ReceiptImageProcessor::class);
    }

    protected function service(): ReceiptService
    {
        return app(ReceiptService::class);
    }

    protected function processed(string $format = 'jpeg', int $w = 80, int $h = 40): ProcessedImage
    {
        return $this->processor()->process($this->image($format, $w, $h));
    }

    /** 画像を登録して Receipt を返す。 */
    protected function attached(?MedicalExpense $expense = null, ?User $owner = null, string $format = 'jpeg', int $w = 80, int $h = 40): Receipt
    {
        $owner ??= $this->alice;
        $expense ??= $this->createExpense([], $owner);

        return $this->service()->attach($owner, $expense, $this->processed($format, $w, $h));
    }

    protected function upload(string $bytes, string $name = 'scan.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    // ---- 合成画像 -------------------------------------------------------------------------

    public const RED = [255, 0, 0];

    public const GREEN = [0, 200, 0];

    public const BLUE = [0, 0, 255];

    public const YELLOW = [255, 255, 0];

    /** 左上=赤 / 右上=緑 / 左下=青 / 右下=黄 の 4 象限の画像。 */
    protected function gd(int $w = 80, int $h = 40): GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        $hw = intdiv($w, 2);
        $hh = intdiv($h, 2);
        foreach ([[0, 0, $hw - 1, $hh - 1, self::RED], [$hw, 0, $w - 1, $hh - 1, self::GREEN], [0, $hh, $hw - 1, $h - 1, self::BLUE], [$hw, $hh, $w - 1, $h - 1, self::YELLOW]] as [$x1, $y1, $x2, $y2, $rgb]) {
            imagefilledrectangle($im, $x1, $y1, $x2, $y2, (int) imagecolorallocate($im, ...$rgb));
        }

        return $im;
    }

    protected function image(string $format = 'jpeg', int $w = 80, int $h = 40): string
    {
        return $this->encodeGd($this->gd($w, $h), $format);
    }

    protected function encodeGd(GdImage $im, string $format): string
    {
        ob_start();
        match ($format) {
            'png' => imagepng($im),
            'webp' => imagewebp($im, null, 95),
            'gif' => imagegif($im),
            default => imagejpeg($im, null, 95),
        };

        return (string) ob_get_clean();
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} 左上・右上・左下・右下の色名（RED/GREEN/BLUE/YELLOW）。 */
    protected function quadrants(string $bytes): array
    {
        $im = imagecreatefromstring($bytes);
        $this->assertInstanceOf(GdImage::class, $im);
        $w = imagesx($im);
        $h = imagesy($im);

        $names = [];
        foreach ([[intdiv($w, 4), intdiv($h, 4)], [intdiv($w * 3, 4), intdiv($h, 4)], [intdiv($w, 4), intdiv($h * 3, 4)], [intdiv($w * 3, 4), intdiv($h * 3, 4)]] as [$x, $y]) {
            $c = imagecolorat($im, $x, $y);
            $px = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
            $best = null;
            $bestDistance = PHP_INT_MAX;
            foreach (['RED' => self::RED, 'GREEN' => self::GREEN, 'BLUE' => self::BLUE, 'YELLOW' => self::YELLOW] as $name => $rgb) {
                $d = ($px[0] - $rgb[0]) ** 2 + ($px[1] - $rgb[1]) ** 2 + ($px[2] - $rgb[2]) ** 2;
                if ($d < $bestDistance) {
                    [$best, $bestDistance] = [$name, $d];
                }
            }
            $names[] = $best;
        }

        return $names;
    }

    // ---- EXIF などのメタデータ入りの合成画像 -------------------------------------------------

    /** 向きだけを持つ最小の TIFF（EXIF）ブロック。$trailer は IFD の後ろに付ける任意のバイト列。 */
    protected function exifTiff(int $orientation, bool $little = true, string $trailer = ''): string
    {
        $u16 = fn (int $v): string => pack($little ? 'v' : 'n', $v);
        $u32 = fn (int $v): string => pack($little ? 'V' : 'N', $v);

        return ($little ? 'II' : 'MM').$u16(42).$u32(8)
            .$u16(1).$u16(0x0112).$u16(3).$u32(1).$u16($orientation)."\0\0"
            .$u32(0).$trailer;
    }

    protected function jpegWithExif(string $jpeg, string $tiff, string $comment = ''): string
    {
        $app1 = "\xFF\xE1".pack('n', 2 + 6 + strlen($tiff))."Exif\0\0".$tiff;
        $com = $comment === '' ? '' : "\xFF\xFE".pack('n', 2 + strlen($comment)).$comment;

        return substr($jpeg, 0, 2).$app1.$com.substr($jpeg, 2);
    }

    protected function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    protected function pngWithExif(string $png, string $tiff, string $text = ''): string
    {
        $extra = $this->pngChunk('eXIf', $tiff).($text === '' ? '' : $this->pngChunk('tEXt', "Comment\0".$text));

        // 署名 8 バイト + IHDR チャンク 25 バイトの直後に挿入する。
        return substr($png, 0, 33).$extra.substr($png, 33);
    }

    protected function webpWithExif(string $webp, string $tiff, int $w, int $h): string
    {
        $imageChunks = substr($webp, 12);
        $this->assertContains(substr($imageChunks, 0, 4), ['VP8 ', 'VP8L'], 'GD の WebP が想定の単純形式ではない');

        $le24 = fn (int $v): string => substr(pack('V', $v), 0, 3);
        $vp8x = 'VP8X'.pack('V', 10).chr(0x08)."\0\0\0".$le24($w - 1).$le24($h - 1);
        $exif = 'EXIF'.pack('V', strlen($tiff)).$tiff.(strlen($tiff) % 2 === 1 ? "\0" : '');
        $body = 'WEBP'.$vp8x.$imageChunks.$exif;

        return 'RIFF'.pack('V', strlen($body)).$body;
    }
}
