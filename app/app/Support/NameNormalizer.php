<?php

namespace App\Support;

use Normalizer;

/**
 * 家族・医療機関などの名称の正規化。
 *
 * - clean(): 表示用。前後の空白（全角空白・ゼロ幅文字を含む）を除き、内部の連続空白を半角 1 つにまとめる。
 * - normalize(): 検索・重複判定用。NFKC 正規化 → 全空白除去 → 英字小文字化。
 *   例: 「ﾔﾏﾀﾞ　Ｔａｒｏ」「ヤマダ taro」「ヤマダTARO」は同じ値になる。
 */
final class NameNormalizer
{
    /** 半角・全角空白、その他の Unicode 空白、ゼロ幅文字。 */
    private const SPACE_PATTERN = '/[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u';

    /** LIKE 用のエスケープ文字（MySQL / SQLite 共通で使える 1 文字）。 */
    public const LIKE_ESCAPE = '!';

    public static function clean(?string $value): string
    {
        $value = self::toValidUtf8($value ?? '');
        $value = preg_replace(self::SPACE_PATTERN, ' ', $value) ?? '';

        return trim($value, ' ');
    }

    public static function normalize(?string $value): string
    {
        $value = self::toValidUtf8($value ?? '');
        $normalized = Normalizer::normalize($value, Normalizer::FORM_KC);
        $value = is_string($normalized) ? $normalized : $value;
        $value = preg_replace(self::SPACE_PATTERN, '', $value) ?? '';

        return mb_strtolower($value, 'UTF-8');
    }

    /** OCR と登録済みマスタを照合するための、法人格を除いた施設名。 */
    public static function facility(string $value): string
    {
        $name = self::normalize($value);

        return preg_replace('/\A(?:医療)?法人(?:社団|財団)?(?:[^()]{1,24}?(?:会|法人))?[()・]*/u', '', $name) ?? $name;
    }

    /** LIKE のワイルドカードをエスケープした部分一致パターン（ESCAPE '!' と併用）。 */
    public static function containsPattern(string $normalized): string
    {
        return '%'.self::escapeLike($normalized).'%';
    }

    public static function prefixPattern(string $normalized): string
    {
        return self::escapeLike($normalized).'%';
    }

    private static function escapeLike(string $value): string
    {
        $e = self::LIKE_ESCAPE;

        return str_replace([$e, '%', '_'], [$e.$e, $e.'%', $e.'_'], $value);
    }

    private static function toValidUtf8(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
    }
}
