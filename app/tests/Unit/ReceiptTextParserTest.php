<?php

namespace Tests\Unit;

use App\Services\Receipts\Ocr\ReceiptTextParser;
use PHPUnit\Framework\TestCase;

/** OCR 本文 → 候補の変換（OCR 本体なしの純粋なテスト）。 */
class ReceiptTextParserTest extends TestCase
{
    private function parse(string $text): array
    {
        return (new ReceiptTextParser)->parse($text);
    }

    private const SAMPLE = "合成領収書\n医療機関：標本中央病院\n氏名：テスト ハナコ\n支払日：令和6年2月29日\n点数：1200 点\n総医療費：12000 円\nお支払額：3600 円\n預り金：5000 円\nお釣り：1400 円\n";

    public function test_extracts_the_four_candidates_and_drops_non_payment_amounts(): void
    {
        $c = $this->parse(self::SAMPLE);

        $this->assertSame(['標本中央病院'], $c['provider']);
        $this->assertSame(['テスト ハナコ'], $c['patient']);
        $this->assertSame(['2024-02-29'], $c['date']);
        $this->assertSame([3600], $c['amount']);
        foreach ([1200, 12000, 5000, 1400] as $excluded) {
            $this->assertNotContains($excluded, $c['amount']);
        }
    }

    public function test_handles_character_spaced_ocr_output(): void
    {
        $c = $this->parse("標 本 中 央 病 院\n氏 名 : テスト ハナコ\n支 払 日 令 和 6 年 2 月 29 日\nお 支 払 額 3 , 6 0 0 円\n預 り 金 5 0 0 0 円");

        $this->assertSame(['標本中央病院'], $c['provider']);
        $this->assertSame('2024-02-29', $c['date'][0]);
        $this->assertSame([3600], $c['amount']);
    }

    public function test_labels_on_one_line_are_split_by_label(): void
    {
        $c = $this->parse('総医療費 12000円 お支払額 3600円 預り金 5000円 お釣り 1400円');

        $this->assertSame([3600], $c['amount']);
    }

    public function test_date_formats_and_leap_days(): void
    {
        $this->assertSame(['2024-02-29'], $this->parse('令和6年2月29日')['date']);
        $this->assertSame(['2024-02-29'], $this->parse('R6.2.29')['date']);
        $this->assertSame(['2024-02-29'], $this->parse('2024/02/29')['date']);
        $this->assertSame(['2019-05-01'], $this->parse('令和元年5月1日')['date']);
        $this->assertSame([], $this->parse('令和5年2月29日')['date'], '2023 年にうるう日はない');
        $this->assertSame([], $this->parse('令和1年4月30日')['date'], '令和は 2019-05-01 から');
        $this->assertSame(['2000-02-29'], $this->parse('平成12年2月29日')['date']);
    }

    public function test_payment_date_lines_come_first(): void
    {
        $dates = $this->parse("診療日 令和6年2月20日\n支払日 令和6年2月29日")['date'];

        $this->assertSame(['2024-02-29', '2024-02-20'], $dates);
    }

    public function test_patient_name_without_label_uses_honorific(): void
    {
        $this->assertSame(['テスト ハナコ'], $this->parse('テスト ハナコ 様')['patient']);
    }

    public function test_no_payment_label_means_no_amount_candidate(): void
    {
        $c = $this->parse("点数 1200 点\n総医療費 12000 円\n預り金 5000 円\nお釣り 1400 円");

        $this->assertSame([], $c['amount']);
    }

    public function test_unreadable_text_has_no_candidates(): void
    {
        $this->assertTrue(ReceiptTextParser::isEmpty($this->parse("~~ ## \n ..")));
        $this->assertFalse(ReceiptTextParser::isEmpty($this->parse(self::SAMPLE)));
    }
}
