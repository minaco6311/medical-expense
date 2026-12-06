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

    public function test_extracts_table_cells_and_prefers_actual_receipt_amount_and_payment_date(): void
    {
        $c = $this->parse("医療法人社団 見本会 標本歯科医院
患者氏名 | 見本　アキ 様 患者番号 98441
診療日 | 令和8年11月28日
会計日 |
Ｒ８．１２．４
総点数 | 290点
合計金額 | 2,900 円
領収額 合計 | 870 円
電話 000-000-0000
初診料"
            ."\f標本歯科");

        $this->assertSame(['標本歯科医院'], $c['provider']);
        $this->assertSame(['見本 アキ'], $c['patient']);
        $this->assertSame(['2026-12-04', '2026-11-28'], $c['date']);
        $this->assertSame('2026-12-04', $c['preferred_date']);
        $this->assertSame([870], $c['amount']);
        $this->assertSame(['treatment'], $c['category']);
    }

    public function test_requires_cross_pass_agreement_before_stripping_an_ambiguous_provider_prefix(): void
    {
        $single = $this->parse('ABC 標本中央病院');
        $this->assertSame(['ABC標本中央病院'], $single['provider']);

        $passes = $this->parse("療 法人 社団 見本 標 本 中 央 病 院\fABC 標本中央病院");
        $this->assertSame('標本中央病院', $passes['provider'][0]);
    }

    public function test_conflicting_payment_dates_and_categories_remain_candidates(): void
    {
        $c = $this->parse("領収日 2026/12/4\n介護保険サービス\f領収日 2026/12/9\n医薬品購入");

        $this->assertSame(['2026-12-04', '2026-12-09'], $c['date']);
        $this->assertArrayNotHasKey('preferred_date', $c);
        $this->assertSame(['care', 'medicine'], $c['category']);
        $this->assertArrayNotHasKey('preferred_category', $c);
    }

    public function test_never_guesses_the_amount_from_points_negative_amounts_or_numbers_without_a_label(): void
    {
        $c = $this->parse("合計金額 290 点\n支払額 -870円\n受付番号 123456\n電話 000-000-0000\n870円");

        $this->assertSame([], $c['amount']);
    }

    public function test_identifies_a_corroborated_currency_box_as_a_review_only_amount(): void
    {
        $header = "診療費請求兼領収書\n標本中央病院\n発行年月日 令和7年3月3日\n診療日 令和7年3月2日";
        $box = "氏名 | 合成 ハナコ\n￥2,570";
        $c = $this->parse($header."\n".$box."\f2,570円 | 診療費");

        $this->assertSame('2025-03-03', $c['preferred_date']);
        $this->assertSame(['treatment'], $c['category']);
        $this->assertSame([2570], $c['amount']);
        $this->assertTrue($c['amount_requires_review']);
        $this->assertSame([], $this->parse($header."\n".$box)['amount'], '同じ金額の別パスが必要');
        $this->assertSame([], $this->parse($header."\n".$box."\f2,770円 | 診療費")['amount'], '不一致の金額を確定候補にしない');
        $this->assertSame([2570], $this->parse($header."\n".$box."\f2,770円 | 2,570円")['amount'], '一度だけ現れた数字は優先しない');
        $ambiguous = $this->parse($header."\n".$box."\n2,770円\f2,770円 | 2,570円");
        $this->assertSame([], $ambiguous['amount'], '複数の金額が別パスでも一致したときは候補にしない');
        $this->assertSame([], $this->parse($header."\n預り金 | ¥2,570\f預り金 | ¥2,570")['amount'], '預り金は除外する');
        $this->assertSame([], $this->parse($header."\n見積書\n".$box."\f2,570円 | 診療費")['amount'], '見積書は除外する');

        $labelled = $this->parse($header."\n".$box."\f2,570円\n支払額2900円");
        $this->assertSame([2900], $labelled['amount']);
        $this->assertArrayNotHasKey('amount_requires_review', $labelled);
    }

    public function test_handles_a_corroborated_zero_amount_without_losing_the_currency_prefix(): void
    {
        $c = $this->parse("領収書\n標本中央病院\n発行日2026/1/2\n¥0\f0円");
        $this->assertSame([0], $c['amount']);
        $this->assertTrue($c['amount_requires_review']);
    }

    // ---- 実際の領収書に近い表記 ------------------------------------------------------------------

    public function test_reads_clinic_department_and_pharmacy_branch_names(): void
    {
        $this->assertSame(['見本ひかり内科'], $this->parse("見本ひかり内科\n診療科: 内科\n")['provider']);
        $this->assertSame(['標本中央病院'], $this->parse("・標本中央病院\n")['provider'], '先頭の記号は名前に含めない');
        $this->assertSame(['標本さくら薬局駅前店'], $this->parse("標本さくら薬局 駅前店\n調剤明細書\n")['provider']);
        $this->assertSame(['見本ファーマシー'], $this->parse("見本ファ一マシ一\n")['provider']);
        $this->assertSame(['見本ひかりクリニック'], $this->parse("見本ひかりクリニツク\n")['provider']);
        $this->assertSame(['見本あおば皮膚科'], $this->parse("医療法人社団 見本会 見本あおば皮膚科\n")['provider']);
        $this->assertSame([], $this->parse("診療科 内科\n担当科 外科\n")['provider'], '診療科の見出しは医療機関名にしない');
    }

    public function test_reads_common_payment_labels_on_real_receipts(): void
    {
        $this->assertSame([2340], $this->parse("一部負担金 2,340円\n保険点数 780点\n")['amount']);
        $this->assertSame([1230], $this->parse("負担額 ¥1,230\n")['amount']);
        $this->assertSame([980], $this->parse("今回請求額\n980円\n")['amount']);
        $this->assertSame([4500], $this->parse("お会計 Y4,500\n")['amount']);
        $this->assertSame([3600], $this->parse("合計点数 1200\n合計 12,000\n領収金額 3,600円\n")['amount'], '領収額があれば合計は使わない');
    }

    public function test_reads_dates_without_era_name_as_reiwa(): void
    {
        $this->assertSame(['2024-02-29'], $this->parse("領収日 6年2月29日\n")['date']);
        $this->assertSame([], $this->parse("生年月日 45年1月2日\n")['date']);
    }

    public function test_reads_patient_after_examinee_label(): void
    {
        $this->assertSame(['テスト ハナコ'], $this->parse("受診者名: テスト ハナコ\n")['patient']);
    }

    public function test_registered_names_found_in_the_text_come_first(): void
    {
        $known = ['providers' => ['医療法人 見本会 見本ひかり内科', '合成クリニック'], 'patients' => ['合成花子', 'ゴウセイハナコ']];
        $c = (new ReceiptTextParser)->parse("見 本 ひ か り 内 科 TEL 000\n合成 花子 様\n領収金額 100円\n", $known);

        $this->assertSame('医療法人 見本会 見本ひかり内科', $c['provider'][0]);
        $this->assertNotContains('合成クリニック', $c['provider']);
        $this->assertSame('合成 花子', $c['patient'][0], '表示は読み取った表記、照合は登録名と同じ正規化キー');
    }
}
