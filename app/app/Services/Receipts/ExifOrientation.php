<?php

namespace App\Services\Receipts;

/**
 * 画像バイト列から EXIF の向き（1〜8）だけを安全に読む。exif 拡張には頼らず、境界を確認しながら
 * JPEG（APP1）・PNG（eXIf チャンク）・WebP（EXIF チャンク）の TIFF ブロックを探す。
 * 読めない・壊れている・範囲外のときは 1（補正なし）を返す。他のメタデータ（位置情報など）は読まない。
 */
final class ExifOrientation
{
    private const TAG_ORIENTATION = 0x0112;

    public static function read(string $bytes, string $mime): int
    {
        $tiff = match ($mime) {
            'image/jpeg' => self::jpegTiff($bytes),
            'image/png' => self::pngTiff($bytes),
            'image/webp' => self::webpTiff($bytes),
            default => null,
        };

        return $tiff === null ? 1 : self::orientationFromTiff($tiff);
    }

    private static function jpegTiff(string $d): ?string
    {
        $len = strlen($d);
        if ($len < 4 || substr($d, 0, 2) !== "\xFF\xD8") {
            return null;
        }

        $pos = 2;
        for ($i = 0; $i < 64 && $pos + 4 <= $len; $i++) {
            if ($d[$pos] !== "\xFF") {
                return null;
            }
            $marker = ord($d[$pos + 1]);
            if ($marker === 0xFF) { // 詰め物
                $pos++;

                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) { // 画像データ開始・終了
                return null;
            }
            if ($marker >= 0xD0 && $marker <= 0xD7 || $marker === 0x01) { // 長さの無いマーカー
                $pos += 2;

                continue;
            }

            $segLen = (ord($d[$pos + 2]) << 8) | ord($d[$pos + 3]);
            if ($segLen < 2 || $pos + 2 + $segLen > $len) {
                return null;
            }
            if ($marker === 0xE1 && $segLen >= 8 && substr($d, $pos + 4, 6) === "Exif\0\0") {
                return substr($d, $pos + 10, $segLen - 8);
            }
            $pos += 2 + $segLen;
        }

        return null;
    }

    private static function pngTiff(string $d): ?string
    {
        $len = strlen($d);
        if ($len < 12 || substr($d, 0, 8) !== "\x89PNG\r\n\x1A\n") {
            return null;
        }

        $pos = 8;
        for ($i = 0; $i < 10_000 && $pos + 12 <= $len; $i++) {
            $size = unpack('N', substr($d, $pos, 4))[1];
            $type = substr($d, $pos + 4, 4);
            if ($pos + 12 + $size > $len) {
                return null;
            }
            if ($type === 'eXIf') {
                return substr($d, $pos + 8, $size);
            }
            if ($type === 'IEND') {
                return null;
            }
            $pos += 12 + $size;
        }

        return null;
    }

    private static function webpTiff(string $d): ?string
    {
        $len = strlen($d);
        if ($len < 20 || substr($d, 0, 4) !== 'RIFF' || substr($d, 8, 4) !== 'WEBP') {
            return null;
        }

        $pos = 12;
        for ($i = 0; $i < 10_000 && $pos + 8 <= $len; $i++) {
            $type = substr($d, $pos, 4);
            $size = unpack('V', substr($d, $pos + 4, 4))[1];
            if ($pos + 8 + $size > $len) {
                return null;
            }
            if ($type === 'EXIF') {
                $data = substr($d, $pos + 8, $size);

                return str_starts_with($data, "Exif\0\0") ? substr($data, 6) : $data;
            }
            $pos += 8 + $size + ($size & 1);
        }

        return null;
    }

    private static function orientationFromTiff(string $t): int
    {
        $len = strlen($t);
        if ($len < 8) {
            return 1;
        }

        $little = match (substr($t, 0, 4)) {
            "II*\0" => true,
            "MM\0*" => false,
            default => null,
        };
        if ($little === null) {
            return 1;
        }

        $u16 = static fn (int $o): int => unpack($little ? 'v' : 'n', substr($t, $o, 2))[1];
        $u32 = static fn (int $o): int => unpack($little ? 'V' : 'N', substr($t, $o, 4))[1];

        $ifd = $u32(4);
        if ($ifd < 8 || $ifd + 2 > $len) {
            return 1;
        }

        $count = min($u16($ifd), 256);
        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($entry + 12 > $len) {
                return 1;
            }
            if ($u16($entry) !== self::TAG_ORIENTATION) {
                continue;
            }
            // 型 SHORT(3)・個数 1 のときだけ読む。値は項目の先頭 2 バイト。
            if ($u16($entry + 2) !== 3 || $u32($entry + 4) !== 1) {
                return 1;
            }
            $value = $u16($entry + 8);

            return $value >= 1 && $value <= 8 ? $value : 1;
        }

        return 1;
    }
}
