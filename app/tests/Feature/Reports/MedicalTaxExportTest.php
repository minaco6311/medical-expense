<?php

namespace Tests\Feature\Reports;

use App\Models\Compensation;
use App\Models\CompensationAllocation;
use App\Models\ExcelExport;
use App\Services\Exports\MedicalTaxExportPlanner;
use App\Services\Exports\MedicalTaxWorkbook;
use Tests\Feature\Compensations\CompensationTestCase;
use ZipArchive;

/** 原本準拠 Excel の出力（合成の原本だけを使う。実際の原本は使わない）。 */
class MedicalTaxExportTest extends CompensationTestCase
{
    private string $dir;

    private string $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/medtax-test-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->template = $this->dir.'/template.xlsx';
        $this->buildTemplate($this->template);
        config(['medical_tax.template' => $this->template, 'medical_tax.template_sha256' => hash_file('sha256', $this->template)]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private const PARTS = [
        '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
        '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
        'xl/worksheets/sheet2.xml' => '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>説明</t></is></c></row></sheetData></worksheet>',
        'xl/calcChain.xml' => '<?xml version="1.0"?><calcChain xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><c r="C3" i="1"/></calcChain>',
        'xl/drawings/drawing1.xml' => '<?xml version="1.0"?><xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"/>',
        'xl/media/image1.png' => "\x89PNG\r\n\x1a\nSYNTHETIC",
    ];

    private const SHEET_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><dimension ref="A1:J1003"/><sheetData>';

    private const SHEET_TAIL = '</sheetData><sheetProtection sheet="1" objects="1"/><dataValidations count="1"><dataValidation type="list" sqref="D9:D1003"><formula1>"該当する"</formula1></dataValidation></dataValidations><pageSetup orientation="landscape"/><drawing r:id="rId1"/></worksheet>';

    private function sheetBody(): string
    {
        return '<row r="3"><c r="C3"><f>SUM(H9:H1003)</f><v>1</v></c><c r="C4"><f>SUM(I9:I1003)</f><v>1</v></c></row>'
            .'<row r="9" spans="1:10" ht="20"><c r="A9"><f>ROW()-8</f><v>1</v></c><c r="B9" s="1" t="inlineStr"><is><t>古い値</t></is></c><c r="H9" s="9" customAttr="keep"><v>5</v></c></row>'
            .'<row r="1004"><c r="A1004"><v>9</v></c><c r="B1004" t="inlineStr"><is><t>範囲外</t></is></c></row>';
    }

    private function buildTemplate(string $path): void
    {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (self::PARTS as $name => $body) {
            $zip->addFromString($name, $body);
        }
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="明細" sheetId="1" r:id="rId1" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/></sheets><calcPr calcId="191029"/></workbook>');
        $zip->addFromString('xl/worksheets/sheet1.xml', self::SHEET_HEAD.$this->sheetBody().self::SHEET_TAIL);
        $zip->close();
    }

    /** @return array{0: array<string, string>, 1: string} 出力の ZIP 部品 */
    private function parts(string $bytes): array
    {
        $file = $this->dir.'/out-'.bin2hex(random_bytes(4)).'.xlsx';
        file_put_contents($file, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $parts[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($file);

        return $parts;
    }

    private function export(string $mode = 'details', int $year = 2026): array
    {
        $bytes = app(MedicalTaxWorkbook::class)->render(app(MedicalTaxExportPlanner::class)->plan($this->alice, $year, $mode)['rows']);

        return $this->parts($bytes);
    }

    private function cell(array $parts, string $ref): string
    {
        $this->assertSame(1, preg_match('~<c r="'.$ref.'"[^>]*?(?:/>|>.*?</c>)~s', $parts['xl/worksheets/sheet1.xml'], $m), $ref.' がありません');

        return $m[0];
    }

    private function text(string $cell): string
    {
        preg_match('~<t[^>]*>(.*?)</t>~s', $cell, $m);

        return html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_XML1);
    }

    public function test_details_rows_cells_and_styles(): void
    {
        $first = $this->createExpense(['paid_on' => '2026-03-05', 'paid_amount' => 5000, 'categories' => ['treatment', 'other']]);
        $comp = $this->makeCompensation(['amount' => 1200]);
        CompensationAllocation::forceCreate(['owner_id' => $this->alice->id, 'compensation_id' => $comp->id, 'medical_expense_id' => $first->id, 'amount' => 1200]);
        $this->createExpense(['paid_on' => '2026-04-01', 'paid_amount' => 300, 'categories' => ['medicine']]);

        $parts = $this->export('details');

        $this->assertSame('合成花子', $this->text($this->cell($parts, 'B9')));
        $this->assertStringContainsString('s="6"', $this->cell($parts, 'B9'));
        $this->assertStringContainsString('t="inlineStr"', $this->cell($parts, 'C9'));
        $this->assertSame('該当する', $this->text($this->cell($parts, 'D9')));
        $this->assertStringNotContainsString('<v>', $this->cell($parts, 'E9'));
        $this->assertSame('該当する', $this->text($this->cell($parts, 'G9')));
        $this->assertSame('<c r="H9" s="5" customAttr="keep"><v>5000</v></c>', $this->cell($parts, 'H9'));
        $this->assertStringContainsString('<v>1200</v>', $this->cell($parts, 'I9'));
        $this->assertSame('2026/03/05', $this->text($this->cell($parts, 'J9')));
        $this->assertStringContainsString('s="40"', $this->cell($parts, 'J9'));
        $this->assertSame('該当する', $this->text($this->cell($parts, 'E10')));
        $this->assertStringContainsString('<v>300</v>', $this->cell($parts, 'H10'));
        // 使わない行は空（原本の古い値は消える）
        $this->assertStringNotContainsString('<v>', $this->cell($parts, 'H11'));
        $this->assertStringContainsString('<row r="1003"', $parts['xl/worksheets/sheet1.xml']);
    }

    public function test_summary_groups_unions_categories_and_caps_per_record(): void
    {
        $a = $this->createExpense(['paid_on' => '2026-03-05', 'paid_amount' => 1000, 'categories' => ['treatment']]);
        $this->createExpense(['paid_on' => '2026-03-05', 'paid_amount' => 2000, 'categories' => ['medicine']]);
        $other = $this->alice->medicalProviders()->create(['name' => '合成薬局', 'type' => 'pharmacy']);
        $this->createExpense(['medical_provider_id' => $other->id, 'paid_on' => '2026-03-05', 'paid_amount' => 400]);
        $this->createExpense(['medical_provider_id' => $other->id, 'paid_on' => '2026-05-06', 'paid_amount' => 600]);
        $comp = $this->makeCompensation(['amount' => 5000]);
        CompensationAllocation::forceCreate(['owner_id' => $this->alice->id, 'compensation_id' => $comp->id, 'medical_expense_id' => $a->id, 'amount' => 5000]);

        $plan = app(MedicalTaxExportPlanner::class)->plan($this->alice, 2026, 'summary');
        $this->assertSame([], $plan['stops']);
        $this->assertCount(2, $plan['rows']);
        $this->assertSame(['treatment', 'medicine'], $plan['rows'][0]['categories']);
        $this->assertSame(3000, $plan['rows'][0]['amount']);
        $this->assertSame(1000, $plan['rows'][0]['applied']); // 超過 4000 円は他の記録へ流用しない
        $this->assertSame('2026/03/05', $plan['rows'][0]['date']);
        $this->assertNull($plan['rows'][1]['date']); // 日付が違うので空欄
        $this->assertSame(4000, $plan['figures']['excess']);

        $parts = $this->export('summary');
        $this->assertStringNotContainsString('<is>', $this->cell($parts, 'J10'));
    }

    public function test_excluded_draft_and_trashed_are_not_output(): void
    {
        $this->createExpense(['paid_amount' => 100]);
        $this->createExpense(['paid_amount' => 200, 'excluded' => true]);
        $this->createExpense(['paid_amount' => 300, 'status' => 'draft']);
        $this->createExpense(['paid_amount' => 400])->delete();

        $plan = app(MedicalTaxExportPlanner::class)->plan($this->alice, 2026, 'details');
        $this->assertCount(1, $plan['rows']);
        $this->assertSame(1, $plan['figures']['excluded_count']);
        $this->assertSame(1, $plan['figures']['unconfirmed']);
    }

    public function test_row_limit_995_ok_996_stops(): void
    {
        $rows = [];
        for ($i = 1; $i <= 996; $i++) {
            $rows[] = ['owner_id' => $this->alice->id, 'uuid' => (string) \Illuminate\Support\Str::uuid(), 'family_member_id' => $this->aliceMember->id,
                'medical_provider_id' => $this->aliceProvider->id, 'paid_on' => '2026-03-05', 'paid_amount' => $i, 'eligible_amount' => $i,
                'excluded' => false, 'categories' => '["treatment"]', 'kind' => 'medical', 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()];
        }
        \Illuminate\Support\Facades\DB::table('medical_expenses')->insert($rows);

        $planner = app(MedicalTaxExportPlanner::class);
        $stops = $planner->plan($this->alice, 2026, 'details')['stops'];
        $this->assertCount(1, $stops);
        $this->assertStringContainsString('995行', $stops[0]);

        \Illuminate\Support\Facades\DB::table('medical_expenses')->where('paid_amount', 996)->delete();
        $this->assertSame([], $planner->plan($this->alice, 2026, 'details')['stops']);
        $parts = $this->export('details');
        $this->assertStringContainsString('<v>995</v>', $this->cell($parts, 'H1003'));
    }

    public function test_name_length_amount_and_formula_like_names(): void
    {
        $planner = app(MedicalTaxExportPlanner::class);
        $this->aliceMember->update(['excel_name' => str_repeat('あ', 10)]);
        $this->aliceProvider->update(['excel_name' => str_repeat('い', 20)]);
        $this->createExpense(['paid_amount' => 999_999_999]);
        $this->assertSame([], $planner->plan($this->alice, 2026, 'details')['stops']);

        $this->aliceMember->update(['excel_name' => str_repeat('あ', 11)]);
        $this->assertCount(1, $planner->plan($this->alice, 2026, 'details')['stops']);
        $this->aliceMember->update(['excel_name' => '=A1&<>"']);
        $this->aliceProvider->update(['excel_name' => str_repeat('い', 21)]);
        $this->assertCount(1, $planner->plan($this->alice, 2026, 'details')['stops']);

        $this->aliceProvider->update(['excel_name' => '+SUM(1)']);
        $this->createExpense(['paid_on' => '2026-03-06', 'paid_amount' => 1_000_000_000]);
        $stops = $planner->plan($this->alice, 2026, 'details')['stops'];
        $this->assertCount(1, $stops);
        $this->assertStringContainsString('999,999,999', $stops[0]);

        \App\Models\MedicalExpense::query()->where('paid_amount', 1_000_000_000)->forceDelete();
        $parts = $this->export('details');
        $cell = $this->cell($parts, 'B9');
        $this->assertStringContainsString('t="inlineStr"', $cell);
        $this->assertStringNotContainsString('<f', $cell);
        $this->assertSame('=A1&<>"', $this->text($cell));
        $this->assertSame('+SUM(1)', $this->text($this->cell($parts, 'C9')));
    }

    public function test_unresolved_compensation_stops_export(): void
    {
        $this->createExpense();
        $this->makeCompensation(['amount' => 500]); // 未配賦

        $plan = app(MedicalTaxExportPlanner::class)->plan($this->alice, 2026, 'summary');
        $this->assertNotSame([], $plan['stops']);
        $this->assertSame(500, $plan['figures']['unallocated']);
    }

    public function test_other_zip_parts_are_kept_and_template_is_untouched(): void
    {
        $this->createExpense();
        $before = hash_file('sha256', $this->template);
        $parts = $this->export('details');

        $this->assertSame($before, hash_file('sha256', $this->template));
        $this->assertEqualsCanonicalizing(array_merge(array_keys(self::PARTS), ['xl/workbook.xml', 'xl/worksheets/sheet1.xml']), array_keys($parts));
        foreach (self::PARTS as $name => $body) {
            $this->assertSame($body, $parts[$name], $name);
        }

        $sheet = $parts['xl/worksheets/sheet1.xml'];
        $this->assertStringContainsString('<c r="C3"><f>SUM(H9:H1003)</f><v>1</v></c><c r="C4"><f>SUM(I9:I1003)</f><v>1</v></c>', $sheet);
        $this->assertStringContainsString('<c r="A9"><f>ROW()-8</f><v>1</v></c>', $sheet);
        $this->assertStringContainsString('<row r="9" spans="1:10" ht="20">', $sheet);
        $this->assertStringContainsString('<row r="1004"><c r="A1004"><v>9</v></c><c r="B1004" t="inlineStr"><is><t>範囲外</t></is></c></row>', $sheet);
        $this->assertStringContainsString(substr(self::SHEET_TAIL, 0, strlen('</sheetData>') + 40), $sheet);
        $this->assertStringEndsWith(self::SHEET_TAIL, $sheet);
        $this->assertStringContainsString('<calcPr calcId="191029" fullCalcOnLoad="1"/>', $parts['xl/workbook.xml']);
        $this->assertStringNotContainsString('<f', $this->cell($parts, 'B10'));
    }

    public function test_missing_or_wrong_template_is_a_japanese_error(): void
    {
        config(['medical_tax.template' => $this->dir.'/none.xlsx']);
        $this->actingAs($this->alice)->get(route('summary.export', ['year' => 2026]))
            ->assertOk()->assertSee('原本ファイルが配置されていません');

        config(['medical_tax.template' => $this->template, 'medical_tax.template_sha256' => str_repeat('0', 64)]);
        $this->actingAs($this->alice)->get(route('summary.export', ['year' => 2026]))
            ->assertOk()->assertSee('想定している版と一致しません');
    }

    public function test_preview_confirm_download_and_history(): void
    {
        $this->createExpense(['paid_amount' => 5000]);
        $this->actingAs($this->alice);

        $page = $this->get(route('summary.export', ['year' => 2026, 'mode' => 'details']));
        $page->assertOk()->assertSee('出力内容を確認')->assertSee('補填の超過');
        preg_match('~name="fingerprint" value="([0-9a-f]{64})"~', $page->getContent(), $m);
        $post = ['year' => '2026', 'mode' => 'details', 'fingerprint' => $m[1]];

        $this->post(route('summary.export.download'), $post)->assertRedirect()->assertSessionHasErrors('export');
        $this->assertSame(0, ExcelExport::count());

        $response = $this->post(route('summary.export.download'), $post + ['confirm' => '1']);
        $response->assertOk();
        $this->assertStringContainsString('medical-expense-2026-details.xlsx', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $history = ExcelExport::first();
        $this->assertSame([$this->alice->id, 2026, 'details', 1], [$history->owner_id, $history->target_year, $history->mode, $history->row_count]);
        $this->assertNotNull($history->exported_at);
    }

    public function test_change_after_preview_is_detected(): void
    {
        $this->createExpense(['paid_amount' => 5000]);
        $this->actingAs($this->alice);
        $page = $this->get(route('summary.export', ['year' => 2026, 'mode' => 'summary']));
        preg_match('~name="fingerprint" value="([0-9a-f]{64})"~', $page->getContent(), $m);

        $this->createExpense(['paid_on' => '2026-06-01', 'paid_amount' => 700]);

        $this->post(route('summary.export.download'), ['year' => '2026', 'mode' => 'summary', 'fingerprint' => $m[1], 'confirm' => '1'])
            ->assertRedirect()->assertSessionHasErrors('export');
        $this->assertSame(0, ExcelExport::count());
    }

    public function test_preview_counts_records_and_rows_and_uses_the_whole_year(): void
    {
        $this->createExpense(['paid_on' => '2024-01-15', 'paid_amount' => 2500]);
        $this->createExpense(['paid_on' => '2024-02-15', 'paid_amount' => 3000]);
        $this->createExpense(['paid_on' => '2024-03-15', 'paid_amount' => 3500]);
        $this->createExpense(['paid_on' => '2024-01-15', 'paid_amount' => 7000], $this->bob);
        $this->actingAs($this->alice);

        $parameters = ['year' => 2024, 'month' => 2, 'family_member_id' => 99999];
        $response = $this->get(route('summary.export', $parameters))->assertOk();
        $plan = $response->viewData('plan');
        $this->assertSame('summary', $plan['mode']);
        $this->assertSame([3, 1, 9000], array_values(array_intersect_key($plan['figures'], array_flip(['records', 'rows', 'net']))));
        $this->assertContains(2024, $response->viewData('years'));
        $plan = $this->get(route('summary.export', $parameters + ['mode' => 'details']))->viewData('plan');
        $this->assertSame([3, 3, 9000], array_values(array_intersect_key($plan['figures'], array_flip(['records', 'rows', 'net']))));
    }

    public function test_history_is_paginated_by_owner_and_sorted_most_recent_first(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            ExcelExport::forceCreate(['owner_id' => $this->alice->id, 'target_year' => 2024, 'mode' => 'summary',
                'row_count' => $i, 'exported_at' => "2026-01-0$i 09:00:00"]);
        }
        ExcelExport::forceCreate(['owner_id' => $this->bob->id, 'target_year' => 2012, 'mode' => 'details',
            'row_count' => 99, 'exported_at' => '2026-04-03 09:00:00']);

        $page = $this->actingAs($this->alice)
            ->get(route('summary.export', ['year' => 2024, 'mode' => 'details']))->assertOk();
        $history = $page->viewData('history');
        $this->assertSame([7, 6, 5, 4, 3], $history->pluck('row_count')->all());
        $this->assertSame(7, $history->total());
        $this->assertStringContainsString('year=2024&mode=details&history_page=2#excel-history', $history->nextPageUrl());
        $this->assertNotContains(2012, $page->viewData('years'), '他の所有者の年度を出力履歴から提示しない');
    }

    public function test_json_download_errors_preserve_the_confirmation_and_fingerprint_guards(): void
    {
        $this->createExpense(['paid_amount' => 5000]);
        $this->actingAs($this->alice);
        $url = route('summary.export.download');
        $input = ['year' => '2026', 'mode' => 'summary', 'fingerprint' => 'stale'];
        $this->postJson($url, $input)->assertUnprocessable()->assertJsonStructure(['message']);
        $this->postJson($url, $input + ['confirm' => '1'])->assertConflict()
            ->assertJsonPath('message', 'プレビュー後に記録または補填が変更されました。内容を確認し直してください。');
        $this->assertSame(0, ExcelExport::count());
    }

    public function test_requires_login_and_other_owner_data_is_not_used(): void
    {
        $this->get(route('summary.export'))->assertRedirect();
        $this->createExpense(['paid_amount' => 9000], $this->bob);

        $plan = app(MedicalTaxExportPlanner::class)->plan($this->alice, 2026, 'details');
        $this->assertSame([], $plan['rows']);
    }
}
