<?php

namespace Tests\Unit;

use App\Support\NameNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NameNormalizerTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function normalizationCases(): array
    {
        return [
            '半角カナと全角英字・全角空白' => ['ﾔﾏﾀﾞ　Ｔａｒｏ', 'ヤマダtaro'],
            '大文字小文字と半角空白' => ['ヤマダ TARO', 'ヤマダtaro'],
            '前後と連続する空白' => ['  合成　 クリニック  ', '合成クリニック'],
            'ゼロ幅空白' => ["合成\u{200B}薬局", '合成薬局'],
            '全角数字と記号' => ['第２合成（分院）', '第2合成(分院)'],
            '囲み文字' => ['㈱合成', '(株)合成'],
            '空白のみ' => ["　 \u{3000}", ''],
        ];
    }

    #[DataProvider('normalizationCases')]
    public function test_normalize(string $input, string $expected): void
    {
        $this->assertSame($expected, NameNormalizer::normalize($input));
    }

    public function test_variants_share_the_same_key(): void
    {
        $keys = array_map(
            NameNormalizer::normalize(...),
            ['ﾔﾏﾀﾞ　Ｔａｒｏ', 'ヤマダ taro', 'ヤマダTARO', ' ヤマダ　ｔａｒｏ '],
        );

        $this->assertCount(1, array_unique($keys));
    }

    public function test_clean_trims_and_collapses_spaces_for_display(): void
    {
        $this->assertSame('合成 太郎', NameNormalizer::clean("　合成　　太郎 \u{200B}"));
        $this->assertSame('', NameNormalizer::clean(null));
    }

    public function test_like_patterns_escape_wildcards(): void
    {
        $this->assertSame('%a!%b!_c!!%', NameNormalizer::containsPattern('a%b_c!'));
        $this->assertSame('x!%%', NameNormalizer::prefixPattern('x%'));
    }

    public function test_invalid_utf8_does_not_break(): void
    {
        $this->assertIsString(NameNormalizer::normalize("合成\xFF"));
    }
}
