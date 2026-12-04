<?php

namespace Tests\Feature\Expenses;

class MedicalExpenseSearchTest extends ExpenseTestCase
{
    /** 一覧に出た記録の ID（表示順）。 */
    private function listedIds(array $query = [], string $route = 'expenses.index'): array
    {
        return $this->actingAs($this->alice)
            ->get(route($route, $query))
            ->assertOk()
            ->viewData('expenses')
            ->getCollection()
            ->pluck('id')
            ->all();
    }

    /** @return array<string, int> ラベル => ID の検索用データ */
    private function seedRecords(): array
    {
        $second = $this->alice->familyMembers()->create(['name' => '合成次郎', 'color' => '#333333']);
        $pharmacy = $this->alice->medicalProviders()->create(['name' => '合成薬局', 'type' => 'pharmacy']);
        $transit = $this->alice->medicalProviders()->create(['name' => '合成電鉄', 'type' => 'transit']);

        $ids = [];
        $ids['jan'] = $this->createExpense(['paid_on' => '2025-12-31', 'paid_amount' => 3000, 'categories' => ['treatment'], 'notes' => '前年末の合成通院'])->id;
        $ids['feb'] = $this->createExpense(['paid_on' => '2026-02-10', 'paid_amount' => 1200, 'categories' => ['medicine'], 'medical_provider_id' => $pharmacy->id, 'notes' => '合成の風邪薬'])->id;
        $ids['mar'] = $this->createExpense(['paid_on' => '2026-03-05', 'paid_amount' => 8000, 'categories' => ['treatment', 'medicine'], 'family_member_id' => $second->id])->id;
        $ids['mar_end'] = $this->createExpense(['paid_on' => '2026-03-31', 'paid_amount' => 500, 'excluded' => true, 'categories' => ['other']])->id;
        $ids['apr_transit'] = $this->createExpense([
            'paid_on' => '2026-04-01', 'paid_amount' => 640, 'kind' => 'transit', 'categories' => ['other'],
            'medical_provider_id' => $transit->id, 'transit_route' => '合成駅〜合成病院前', 'transit_direction' => 'round_trip',
        ])->id;
        $ids['draft'] = $this->createExpense([
            'paid_on' => null, 'paid_amount' => null, 'family_member_id' => null, 'medical_provider_id' => null,
            'categories' => null, 'status' => 'draft', 'notes' => '合成の下書き',
        ])->id;
        $ids['member2'] = $second->id;
        $ids['pharmacy'] = $pharmacy->id;
        $ids['transit_provider'] = $transit->id;

        return $ids;
    }

    public function test_default_order_is_newest_paid_on_first_and_drafts_last(): void
    {
        $ids = $this->seedRecords();

        $this->assertSame(
            [$ids['apr_transit'], $ids['mar_end'], $ids['mar'], $ids['feb'], $ids['jan'], $ids['draft']],
            $this->listedIds(),
        );
    }

    public function test_sorting_by_date_and_amount(): void
    {
        $ids = $this->seedRecords();

        $this->assertSame(
            [$ids['draft'], $ids['jan'], $ids['feb'], $ids['mar'], $ids['mar_end'], $ids['apr_transit']],
            $this->listedIds(['sort' => 'paid_on_asc']),
        );
        $this->assertSame(
            [$ids['mar'], $ids['jan'], $ids['feb'], $ids['apr_transit'], $ids['mar_end'], $ids['draft']],
            $this->listedIds(['sort' => 'paid_amount_desc']),
        );
        $this->assertSame(
            [$ids['draft'], $ids['mar_end'], $ids['apr_transit'], $ids['feb'], $ids['jan'], $ids['mar']],
            $this->listedIds(['sort' => 'paid_amount_asc']),
        );

        // 不正な並び順は入力エラーとして扱い、結果を空にする。
        $response = $this->actingAs($this->alice)->get(route('expenses.index', ['sort' => 'drop table']))->assertOk();
        $this->assertTrue($response->viewData('search')->hasErrors());
        $this->assertSame([], $this->listedIds(['sort' => 'drop table']));
    }

    public function test_date_range_is_inclusive(): void
    {
        $ids = $this->seedRecords();

        $this->assertEqualsCanonicalizing(
            [$ids['mar'], $ids['mar_end']],
            $this->listedIds(['from' => '2026-03-05', 'to' => '2026-03-31']),
        );
        $this->assertEqualsCanonicalizing(
            [$ids['jan'], $ids['feb']],
            $this->listedIds(['to' => '2026-02-10']),
        );
        $this->assertEqualsCanonicalizing(
            [$ids['apr_transit']],
            $this->listedIds(['from' => '2026-04-01']),
        );
    }

    public function test_invalid_dates_show_errors_and_return_nothing(): void
    {
        $this->seedRecords();

        $response = $this->actingAs($this->alice)->get(route('expenses.index', ['from' => '2026-03-31', 'to' => '2026-03-01']))->assertOk();
        $this->assertTrue($response->viewData('search')->hasErrors());
        $this->assertSame(0, $response->viewData('expenses')->total());
        $response->assertSee('終了日は開始日以降にしてください。');

        $this->assertSame([], $this->listedIds(['from' => '2026-13-45']));
        $this->assertSame([], $this->listedIds(['month' => '13']));
        $this->assertSame([], $this->listedIds(['category' => 'unknown']));
    }

    public function test_year_and_month_filters(): void
    {
        $ids = $this->seedRecords();

        $this->assertEqualsCanonicalizing([$ids['jan']], $this->listedIds(['year' => '2025']));
        $this->assertEqualsCanonicalizing(
            [$ids['feb'], $ids['mar'], $ids['mar_end'], $ids['apr_transit']],
            $this->listedIds(['year' => '2026']),
        );
        $this->assertEqualsCanonicalizing([$ids['mar'], $ids['mar_end']], $this->listedIds(['year' => '2026', 'month' => '3']));
        $this->assertEqualsCanonicalizing([$ids['mar'], $ids['mar_end']], $this->listedIds(['month' => '3']));
        $this->assertEqualsCanonicalizing([$ids['jan']], $this->listedIds(['year' => '2025', 'month' => '12']));
        $this->assertSame([], $this->listedIds(['year' => '2025', 'month' => '3']));
    }

    public function test_family_and_provider_filters(): void
    {
        $ids = $this->seedRecords();

        $this->assertSame([$ids['mar']], $this->listedIds(['family_member_id' => $ids['member2']]));
        $this->assertSame([$ids['feb']], $this->listedIds(['medical_provider_id' => $ids['pharmacy']]));
        $this->assertSame([$ids['apr_transit']], $this->listedIds(['medical_provider_id' => $ids['transit_provider']]));
    }

    public function test_archived_master_can_still_be_used_as_a_filter(): void
    {
        $ids = $this->seedRecords();
        $this->alice->medicalProviders()->whereKey($ids['pharmacy'])->first()->archive();

        $this->assertSame([$ids['feb']], $this->listedIds(['medical_provider_id' => $ids['pharmacy']]));
    }

    public function test_kind_category_excluded_and_status_filters(): void
    {
        $ids = $this->seedRecords();

        $this->assertSame([$ids['apr_transit']], $this->listedIds(['kind' => 'transit']));
        $this->assertEqualsCanonicalizing([$ids['jan'], $ids['mar']], $this->listedIds(['category' => 'treatment']));
        $this->assertEqualsCanonicalizing([$ids['feb'], $ids['mar']], $this->listedIds(['category' => 'medicine']));
        $this->assertEqualsCanonicalizing([$ids['mar_end'], $ids['apr_transit']], $this->listedIds(['category' => 'other']));
        $this->assertSame([], $this->listedIds(['category' => 'care']));

        $this->assertSame([$ids['mar_end']], $this->listedIds(['excluded' => '1']));
        $this->assertCount(5, $this->listedIds(['excluded' => '0']));

        $this->assertSame([$ids['draft']], $this->listedIds(['status' => 'draft']));
        $this->assertCount(5, $this->listedIds(['status' => 'confirmed']));
    }

    public function test_free_word_search(): void
    {
        $ids = $this->seedRecords();

        $this->assertSame([$ids['feb']], $this->listedIds(['q' => '風邪薬']), '備考');
        $this->assertSame([$ids['apr_transit']], $this->listedIds(['q' => '病院前']), '区間');
        $this->assertSame([$ids['mar']], $this->listedIds(['q' => '次郎']), '家族名');
        $this->assertSame([$ids['feb']], $this->listedIds(['q' => '薬局']), '医療機関名');
        $this->assertSame([$ids['draft']], $this->listedIds(['q' => '下書き']));
        $this->assertSame([], $this->listedIds(['q' => '存在しない語']));

        // LIKE のワイルドカードはリテラルとして扱う。
        $this->assertSame([], $this->listedIds(['q' => '%']));
        $this->assertSame([], $this->listedIds(['q' => '_']));
    }

    public function test_filters_combine_with_and(): void
    {
        $ids = $this->seedRecords();

        $this->assertSame(
            [$ids['mar']],
            $this->listedIds(['year' => '2026', 'category' => 'treatment', 'family_member_id' => $ids['member2'], 'excluded' => '0', 'status' => 'confirmed']),
        );
        $this->assertSame([], $this->listedIds(['year' => '2025', 'category' => 'medicine']));
    }

    public function test_soft_deleted_records_are_excluded_from_list_totals_and_filters(): void
    {
        $ids = $this->seedRecords();
        $this->alice->medicalExpenses()->whereKey($ids['mar'])->first()->delete();

        $this->assertNotContains($ids['mar'], $this->listedIds());
        $this->assertNotContains($ids['mar'], $this->listedIds(['category' => 'treatment']));
        $this->assertSame([$ids['mar']], $this->listedIds([], 'expenses.trash'));

        $response = $this->actingAs($this->alice)->get(route('expenses.index'))->assertOk();
        // 3000 + 1200 + 500 + 640 = 5340（削除した 8000 円は含めない）
        $this->assertSame(5, $response->viewData('totals')['count']);
        $this->assertSame(5340, $response->viewData('totals')['paid']);
    }

    public function test_totals_reflect_filters_and_excluded_amounts(): void
    {
        $this->seedRecords();

        $response = $this->actingAs($this->alice)->get(route('expenses.index', ['year' => '2026', 'status' => 'confirmed']))->assertOk();
        $totals = $response->viewData('totals');

        $this->assertSame(4, $totals['count']);
        $this->assertSame(1200 + 8000 + 500 + 640, $totals['paid']);
        $this->assertSame(1200 + 8000 + 0 + 640, $totals['eligible'], '対象外の記録の対象額は0円');
        $response->assertSee('支払額合計 10,340円')->assertSee('対象額合計 9,840円');
    }

    public function test_pagination_keeps_filters_and_pages_through_all_records(): void
    {
        foreach (range(1, 30) as $i) {
            $this->createExpense([
                'paid_on' => sprintf('2026-05-%02d', $i),
                'paid_amount' => $i * 100,
                'notes' => '合成ページ送り',
            ]);
        }
        $this->createExpense(['notes' => '別のメモ']);

        $first = $this->actingAs($this->alice)->get(route('expenses.index', ['q' => 'ページ送り']))->assertOk();
        $paginator = $first->viewData('expenses');
        $this->assertSame(30, $paginator->total());
        $this->assertCount(25, $paginator->items());
        $this->assertStringContainsString('q=', (string) $paginator->nextPageUrl());
        $first->assertSee('1 / 2 ページ（全30件）');

        $second = $this->actingAs($this->alice)->get(route('expenses.index', ['q' => 'ページ送り', 'page' => 2]))->assertOk();
        $this->assertCount(5, $second->viewData('expenses')->items());
        $this->assertNotNull($second->viewData('expenses')->previousPageUrl());

        $asc = $this->actingAs($this->alice)->get(route('expenses.index', ['q' => 'ページ送り', 'sort' => 'paid_on_asc', 'page' => 2]))->assertOk();
        $this->assertSame('2026-05-26', $asc->viewData('expenses')->items()[0]->paid_on->format('Y-m-d'));
    }

    public function test_listing_does_not_trigger_lazy_loading_for_masters(): void
    {
        $this->seedRecords();

        // preventLazyLoading が有効（非 production）でも、一覧とゴミ箱が例外なく表示できる。
        $this->actingAs($this->alice)->get(route('expenses.index'))->assertOk()->assertSee('合成花子')->assertSee('合成薬局');
        $this->actingAs($this->alice)->get(route('expenses.trash'))->assertOk();
    }

    public function test_filter_form_shows_current_conditions(): void
    {
        $this->seedRecords();

        $this->actingAs($this->alice)->get(route('expenses.index', ['q' => '風邪', 'year' => '2026', 'status' => 'draft']))
            ->assertOk()
            ->assertSee('value="風邪"', false)
            ->assertSee('value="2026"', false)
            ->assertSee('フリーワード')
            ->assertSee('通院日が新しい順');
    }
}
