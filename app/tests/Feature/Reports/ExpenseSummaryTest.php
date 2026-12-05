<?php

namespace Tests\Feature\Reports;

use App\Models\Compensation;
use App\Models\CompensationAllocation;
use App\Models\User;
use App\Services\Reports\ExpenseSummary;
use Tests\Feature\Compensations\CompensationTestCase;

/** 集計サービスとホーム・集計画面（合成データのみ）。 */
class ExpenseSummaryTest extends CompensationTestCase
{
    private function summary(?User $owner = null, int $year = 2026, array $filters = []): array
    {
        return app(ExpenseSummary::class)->summarize($owner ?? $this->alice, $year, $filters);
    }

    private function allocate(Compensation $compensation, int $expenseId, int $amount, ?User $owner = null): void
    {
        CompensationAllocation::forceCreate([
            'owner_id' => ($owner ?? $this->alice)->id,
            'compensation_id' => $compensation->id,
            'medical_expense_id' => $expenseId,
            'amount' => $amount,
        ]);
    }

    public function test_only_own_confirmed_undeleted_records_are_counted(): void
    {
        $this->createExpense(['paid_amount' => 1000]);
        $this->createExpense(['paid_amount' => 9000], $this->bob);
        $this->createExpense(['paid_amount' => 7000, 'status' => 'draft']);
        $this->createExpense(['paid_amount' => 3000])->delete();

        $s = $this->summary();
        $this->assertSame(1, $s['totals']['count']);
        $this->assertSame(1000, $s['totals']['paid']);
        $this->assertSame(9000, $this->summary($this->bob)['totals']['paid']);
    }

    public function test_foreign_filter_ids_return_empty_with_errors(): void
    {
        $this->createExpense();
        $s = $this->summary(null, 2026, ['family_member_id' => $this->bobMember->id]);

        $this->assertTrue($s['errors']->isNotEmpty());
        $this->assertSame(0, $s['totals']['count']);
    }

    public function test_calendar_year_boundaries_and_leap_day(): void
    {
        $this->createExpense(['paid_on' => '2025-12-31', 'paid_amount' => 100]);
        $this->createExpense(['paid_on' => '2026-01-01', 'paid_amount' => 200]);
        $this->createExpense(['paid_on' => '2024-02-29', 'paid_amount' => 400]);
        $this->createExpense(['paid_on' => '2024-03-01', 'paid_amount' => 800]);

        $this->assertSame(100, $this->summary(null, 2025)['totals']['paid']);
        $s = $this->summary(null, 2026);
        $this->assertSame(200, $s['totals']['paid']);
        $this->assertSame(200, $s['by_month'][0]['paid']);

        $leap = $this->summary(null, 2024);
        $this->assertSame(1200, $leap['totals']['paid']);
        $this->assertSame(400, $leap['by_month'][1]['paid']);
        $this->assertSame(400, $this->summary(null, 2024, ['month' => 2])['totals']['paid']);
        $this->assertSame(800, $this->summary(null, 2024, ['month' => 3])['totals']['paid']);
        $this->assertCount(12, $leap['by_month']);
    }

    public function test_all_axes(): void
    {
        $other = $this->alice->familyMembers()->create(['name' => '合成次郎', 'color' => '#333333']);
        $clinic2 = $this->alice->medicalProviders()->create(['name' => '合成薬局', 'type' => 'pharmacy']);

        $this->createExpense(['paid_on' => '2026-01-10', 'paid_amount' => 1000]);
        $this->createExpense(['paid_on' => '2026-01-20', 'paid_amount' => 2000, 'excluded' => true]);
        $this->createExpense(['paid_on' => '2026-02-01', 'paid_amount' => 4000, 'family_member_id' => $other->id, 'medical_provider_id' => $clinic2->id]);
        $this->createExpense(['paid_on' => '2026-02-02', 'paid_amount' => 8000, 'family_member_id' => $other->id]);

        $s = $this->summary();
        $this->assertSame(15000, $s['totals']['paid']);
        $this->assertSame(13000, $s['totals']['eligible']);
        $this->assertSame(2000, $s['totals']['excluded']);

        $this->assertSame([3000, 12000], array_column($s['by_family'], 'paid'));
        $this->assertSame([11000, 4000], array_column($s['by_provider'], 'paid'));
        $this->assertCount(3, $s['by_family_provider']);
        $this->assertSame(
            [3000, 8000, 4000],
            array_column($s['by_family_provider'], 'paid'),
        );
        $this->assertSame(3000, $s['by_month'][0]['paid'] + 0);
        $this->assertSame(12000, $s['by_month'][1]['paid']);

        $this->assertSame(4000, $this->summary(null, 2026, ['family_member_id' => $other->id, 'medical_provider_id' => $clinic2->id])['totals']['paid']);
        $this->assertSame(12000, $this->summary(null, 2026, ['family_member_id' => $other->id])['totals']['paid']);
        $this->assertSame(3000, $this->summary(null, 2026, ['month' => 1])['totals']['paid']);
    }

    public function test_multiple_categories_overlap_but_total_once(): void
    {
        $this->createExpense(['paid_amount' => 1000, 'categories' => ['treatment', 'medicine']]);
        $this->createExpense(['paid_amount' => 500, 'categories' => ['medicine']]);

        $s = $this->summary();
        $this->assertSame(1500, $s['totals']['paid']);
        $this->assertSame(2, $s['totals']['count']);
        $byLabel = array_column($s['by_category'], 'paid', 'category');
        $this->assertSame(1000, $byLabel['treatment']);
        $this->assertSame(1500, $byLabel['medicine']);
        $this->assertSame(1500, $this->summary(null, 2026, ['category' => 'medicine'])['totals']['paid']);
        $this->assertSame(1000, $this->summary(null, 2026, ['category' => 'treatment'])['totals']['paid']);
    }

    public function test_compensation_is_capped_per_record(): void
    {
        $a = $this->createExpense(['paid_amount' => 3000]);
        $this->createExpense(['paid_amount' => 4000, 'paid_on' => '2026-04-01']);
        $comp = $this->makeCompensation(['amount' => 5000]);
        $this->allocate($comp, $a->id, 5000);

        $t = $this->summary()['totals'];
        $this->assertSame(7000, $t['eligible']);
        $this->assertSame(3000, $t['applied']);
        $this->assertSame(4000, $t['net']);
        $this->assertSame(5000, $t['recorded_actual']);
        $this->assertSame(0, $t['recorded_estimated']);
    }

    public function test_invalid_and_unallocated_compensation_warn_but_summary_remains(): void
    {
        $a = $this->createExpense(['paid_amount' => 3000]);
        $draft = $this->createExpense(['paid_amount' => 100, 'status' => 'draft']);
        $comp = $this->makeCompensation(['amount' => 2000, 'kind' => 'estimated']);
        $this->allocate($comp, $draft->id, 1000);
        $this->makeCompensation(['amount' => 700]);

        $s = $this->summary();
        $this->assertSame(3000, $s['totals']['net']);
        $this->assertSame(700, $s['totals']['recorded_actual']);
        $this->assertSame(2000, $s['totals']['recorded_estimated']);
        $this->assertFalse($s['compensation']['can_export']);
        $this->assertNotEmpty($s['compensation']['blockers']);
        $this->assertCount(1, $s['compensation']['stale']);
        $this->assertSame(1000, $s['compensation']['stale_total']);

        $this->actingAs($this->alice)->get(route('summary.index', ['year' => 2026]))
            ->assertOk()->assertSee('補填に未解決の項目があります')->assertSee('差引対象医療費');
        $this->assertSame($a->id, $s['records'][0]['expense']->id);
    }

    public function test_unconfirmed_counts_undated_drafts(): void
    {
        $this->createExpense(['status' => 'draft', 'paid_on' => null, 'paid_amount' => null]);
        $this->createExpense(['status' => 'draft', 'paid_on' => '2026-05-01']);
        $this->createExpense(['status' => 'draft', 'paid_on' => '2025-05-01']);
        $this->createExpense(['status' => 'draft', 'paid_on' => null, 'paid_amount' => null], $this->bob);
        $this->createExpense();

        $u = app(ExpenseSummary::class)->unconfirmed($this->alice, 2026);
        $this->assertSame(['total' => 2, 'dated' => 1, 'undated' => 1], $u);
    }

    public function test_home_shows_year_select_amounts_and_entry_links(): void
    {
        $this->createExpense(['paid_amount' => 1200]);
        $this->createExpense(['paid_amount' => 999], $this->bob);

        $this->actingAs($this->alice)->get(route('home', ['year' => 2026]))
            ->assertOk()
            ->assertSee('1,200円')
            ->assertDontSee('999円')
            ->assertSee('差引対象医療費')
            ->assertSee('税務上の控除額・還付額は申告時に確認してください')
            ->assertSee('領収書を撮影・取り込む')
            ->assertSee('手入力で記録する')
            ->assertSee('最近の記録')
            ->assertSee('未確認の下書き')
            ->assertSee('name="year"', false);
    }

    public function test_summary_page_has_chart_and_text_table(): void
    {
        $this->createExpense(['paid_amount' => 1200]);

        $this->actingAs($this->alice)->get(route('summary.index', ['year' => 2026, 'month' => 3]))
            ->assertOk()
            ->assertSee('month-chart__bar', false)
            ->assertSee('月別の金額（グラフと同じ内容）')
            ->assertSee('区分別は複数区分の記録が各区分に重複して含まれます');
    }

    public function test_guest_cannot_view_summary(): void
    {
        $this->get(route('summary.index'))->assertRedirect(route('login'));
    }
}
