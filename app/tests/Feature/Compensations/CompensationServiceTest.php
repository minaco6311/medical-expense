<?php

namespace Tests\Feature\Compensations;

use App\Models\Compensation;
use App\Models\CompensationAllocation;
use App\Services\Compensations\CompensationReport;
use App\Services\Expenses\ConfirmationRequired;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 給付・配賦の書き込み規則と集計（合成データのみ）。
 */
class CompensationServiceTest extends CompensationTestCase
{
    private function report(int $year = 2026): array
    {
        return app(CompensationReport::class)->forYear($this->alice, $year);
    }

    public function test_spec_example_applied_net_excel_and_actual_amounts(): void
    {
        $target = $this->createExpense(['paid_amount' => 3000]);
        $other = $this->createExpense(['paid_amount' => 4000]);
        $compensation = $this->makeCompensation(['amount' => 5000]);

        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$target->id => 5000, $other->id => 0]));

        $report = $this->report();
        $totals = $report['totals'];
        $this->assertSame(4000, $totals['net_total']);          // 差引
        $this->assertSame(3000, $totals['excel_amount']);       // Excel 用補填
        $this->assertSame(5000, $totals['actual_compensation']); // 実補填
        $this->assertSame(2000, $totals['excess_total']);
        $this->assertSame(0, $totals['unallocated_total']);
        $this->assertTrue($report['can_export']);

        // 配賦 0 は行を作らない。超過は別の記録に流用されない。
        $this->assertSame(1, $this->allocationCount($compensation));
        $byId = collect($report['records'])->keyBy(fn ($r) => $r['expense']->id);
        $this->assertSame(3000, $byId[$target->id]['applied']);
        $this->assertSame(2000, $byId[$target->id]['excess']);
        $this->assertSame(0, $byId[$other->id]['applied']);
        $this->assertSame(4000, $byId[$other->id]['net']);
    }

    public function test_applied_is_min_per_record(): void
    {
        $this->assertSame(3000, CompensationReport::applied(3000, 5000));
        $this->assertSame(2000, CompensationReport::applied(3000, 2000));
        $this->assertSame(0, CompensationReport::applied(0, 2000));
    }

    public function test_actual_and_estimated_are_kept_apart(): void
    {
        $expense = $this->createExpense(['paid_amount' => 3000]);
        $actual = $this->makeCompensation(['amount' => 1000, 'kind' => 'actual']);
        $estimated = $this->makeCompensation(['amount' => 4000, 'kind' => 'estimated']);

        $this->recorder()->allocate($this->alice, $actual, $this->rows([$expense->id => 1000]));
        $this->recorder()->allocate($this->alice, $estimated, $this->rows([$expense->id => 4000]));

        $report = $this->report();
        $this->assertSame(1000, $report['totals']['actual_compensation']);
        $this->assertSame(4000, $report['totals']['estimated_compensation']);
        $this->assertSame(1000, $report['totals']['applied_actual']);
        $this->assertSame(2000, $report['totals']['applied_estimated']);
        $this->assertSame(3000, $report['totals']['excel_amount']);
        $this->assertSame(2000, $report['totals']['excess_total']);
        $this->assertTrue($report['includes_estimated']);
    }

    public function test_duplicate_expense_in_one_update_is_rejected_and_resubmitting_never_doubles(): void
    {
        $expense = $this->createExpense();
        $compensation = $this->makeCompensation();

        $this->assertInvalid(fn () => $this->recorder()->allocate($this->alice, $compensation, [
            ['expense_id' => $expense->id, 'amount' => 1000],
            ['expense_id' => (string) $expense->id, 'amount' => 1000],
        ]));
        $this->assertSame(0, $this->allocationCount());

        for ($i = 0; $i < 3; $i++) {
            $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 2000]));
        }
        $this->assertSame(1, $this->allocationCount());
        $this->assertSame(2000, CompensationAllocation::query()->sole()->amount);

        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 2500]));
        $this->assertSame(1, $this->allocationCount());
        $this->assertSame(2500, CompensationAllocation::query()->sole()->amount);
    }

    public function test_database_rejects_duplicate_pair_and_cross_owner_pair(): void
    {
        $expense = $this->createExpense();
        $compensation = $this->makeCompensation();
        $bobExpense = $this->createExpense([], $this->bob);
        $bobCompensation = $this->makeCompensation([], $this->bob);

        $insert = fn (int $owner, int $compensationId, int $expenseId) => DB::table('compensation_allocations')->insert([
            'owner_id' => $owner, 'compensation_id' => $compensationId, 'medical_expense_id' => $expenseId, 'amount' => 1,
        ]);

        $insert($this->alice->id, $compensation->id, $expense->id);

        foreach ([
            fn () => $insert($this->alice->id, $compensation->id, $expense->id),            // 給付×記録の一意
            fn () => $insert($this->alice->id, $compensation->id, $bobExpense->id),         // 他人の記録
            fn () => $insert($this->alice->id, $bobCompensation->id, $expense->id),         // 他人の給付
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('QueryException が投げられませんでした。');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_total_over_compensation_is_rejected_without_partial_writes(): void
    {
        $a = $this->createExpense(['paid_amount' => 4000]);
        $b = $this->createExpense(['paid_amount' => 4000]);
        $compensation = $this->makeCompensation(['amount' => 5000]);

        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$a->id => 3000]));
        $this->assertInvalid(fn () => $this->recorder()->allocate($this->alice, $compensation, $this->rows([$a->id => 3000, $b->id => 2001])));

        $this->assertSame(1, $this->allocationCount());
        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$a->id => 3000, $b->id => 2000]));
        $this->assertSame(2, $this->allocationCount());
    }

    public function test_lowering_amount_below_allocated_or_changing_year_with_allocations_is_rejected(): void
    {
        $expense = $this->createExpense();
        $compensation = $this->makeCompensation(['amount' => 5000]);
        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 4000]));

        $this->assertInvalid(fn () => $this->recorder()->update($this->alice, $compensation, ['target_year' => 2026, 'kind' => 'actual', 'amount' => 3999]), 'amount');
        $this->assertInvalid(fn () => $this->recorder()->update($this->alice, $compensation, ['target_year' => 2025, 'kind' => 'actual', 'amount' => 5000]), 'target_year');

        $updated = $this->recorder()->update($this->alice, $compensation, ['target_year' => 2026, 'kind' => 'estimated', 'amount' => 4000, 'notes' => '  合成メモ ']);
        $this->assertSame(4000, $updated->amount);
        $this->assertSame('合成メモ', $updated->notes);
        $this->assertSame('estimated', $updated->kind->value);
    }

    public function test_cross_owner_expense_and_compensation_are_rejected(): void
    {
        $bobExpense = $this->createExpense([], $this->bob);
        $aliceCompensation = $this->makeCompensation();
        $bobCompensation = $this->makeCompensation([], $this->bob);

        // 他の所有者の記録は「存在しない記録」と同じ扱い。
        $this->assertInvalid(fn () => $this->recorder()->allocate($this->alice, $aliceCompensation, $this->rows([$bobExpense->id => 100])));
        $this->assertInvalid(fn () => $this->recorder()->allocate($this->alice, $aliceCompensation, $this->rows([999999 => 0])));
        $this->assertSame(0, $this->allocationCount());

        // 他の所有者の給付は操作できない。
        foreach ([
            fn () => $this->recorder()->allocate($this->alice, $bobCompensation, []),
            fn () => $this->recorder()->update($this->alice, $bobCompensation, ['target_year' => 2026, 'kind' => 'actual', 'amount' => 1]),
            fn () => $this->recorder()->delete($this->alice, $bobCompensation),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('ModelNotFoundException が投げられませんでした。');
            } catch (ModelNotFoundException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(5000, $bobCompensation->fresh()->amount);
    }

    public function test_draft_trashed_wrong_year_and_zero_eligible_targets_are_rejected(): void
    {
        $draft = $this->createExpense(['status' => 'draft']);
        $trashed = $this->createExpense();
        $trashed->delete();
        $otherYear = $this->createExpense(['paid_on' => '2025-12-31']);
        $excluded = $this->createExpense(['excluded' => true]);
        $zero = $this->createExpense(['paid_amount' => 3000, 'eligible_amount' => 0]);
        $compensation = $this->makeCompensation();

        foreach ([$draft, $trashed, $otherYear, $excluded, $zero] as $expense) {
            $this->assertInvalid(fn () => $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 100])));
        }
        // 対象外への 0 円は「配賦なし」なので書き込みもエラーも無い（自動配賦もしない）。
        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$excluded->id => 0]));
        $this->assertSame(0, $this->allocationCount());
    }

    public function test_nothing_is_allocated_automatically(): void
    {
        $this->createExpense();
        $this->makeCompensation();
        $this->assertSame(0, $this->allocationCount());
        $report = $this->report();
        $this->assertSame(5000, $report['totals']['unallocated_total']);
        $this->assertSame(0, $report['totals']['excel_amount']);
    }

    public function test_partial_and_unallocated_block_export_and_full_does_not(): void
    {
        $expense = $this->createExpense(['paid_amount' => 3000]);
        $compensation = $this->makeCompensation(['amount' => 5000]);

        $report = $this->report();
        $this->assertFalse($report['can_export']);
        $this->assertStringContainsString('未配賦', $report['blockers'][0]);

        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 3000]));
        $report = $this->report();
        $this->assertFalse($report['can_export']);
        $this->assertStringContainsString('一部のみ配賦', $report['blockers'][0]);
        $this->assertSame(2000, $report['totals']['unallocated_total']);

        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 5000]));
        $this->assertTrue($this->report()['can_export']);
    }

    public function test_allocation_to_a_record_trashed_later_is_not_applied_and_blocks_until_released(): void
    {
        $expense = $this->createExpense(['paid_amount' => 3000]);
        $compensation = $this->makeCompensation(['amount' => 3000]);
        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 3000]));

        $expense->delete();
        $report = $this->report();
        $this->assertSame(0, $report['totals']['excel_amount']);
        $this->assertSame(0, $report['totals']['actual_compensation']);
        $this->assertSame(3000, $report['totals']['stale_total']);
        $this->assertFalse($report['can_export']);

        // 全体置き換えなので、無効な配賦は保存で解除される。
        $this->recorder()->allocate($this->alice, $compensation, []);
        $this->assertSame(0, $this->allocationCount());
    }

    public function test_filed_year_needs_confirmation_for_new_and_existing_years(): void
    {
        $this->registerYear(2025, filed: true);
        $this->registerYear(2026);
        $attrs = ['target_year' => 2025, 'kind' => 'actual', 'amount' => 1000];

        // 新規（申告済み年度）
        try {
            $this->recorder()->create($this->alice, $attrs);
            $this->fail('ConfirmationRequired が投げられませんでした。');
        } catch (ConfirmationRequired $e) {
            $this->assertArrayHasKey('filed_year', $e->messages);
        }
        $this->assertSame(0, $this->alice->compensations()->count());
        $filed = $this->recorder()->create($this->alice, $attrs, ['filed_year']);

        // 既存の年が申告済み → 未申告の年へ移すにも確認が必要。
        $this->assertRaises(fn () => $this->recorder()->update($this->alice, $filed,['target_year' => 2026, 'kind' => 'actual', 'amount' => 1000]), ConfirmationRequired::class);
        $this->assertSame(2025, $filed->fresh()->target_year);

        // 未申告の年から申告済みの年へ移す（新しい年が申告済み）にも確認が必要。
        $open = $this->makeCompensation(['target_year' => 2026]);
        $this->assertRaises(fn () => $this->recorder()->update($this->alice, $open,['target_year' => 2025, 'kind' => 'actual', 'amount' => 5000]), ConfirmationRequired::class);
        $this->assertSame(2026, $open->fresh()->target_year);

        // 削除も確認が必要。
        $this->assertRaises(fn () => $this->recorder()->delete($this->alice, $filed), ConfirmationRequired::class);
        $this->recorder()->delete($this->alice, $filed, ['filed_year']);
        $this->assertNull($filed->fresh());
    }

    public function test_filed_year_allocation_change_needs_confirmation_but_unchanged_resave_does_not(): void
    {
        $expense = $this->createExpense();
        $compensation = $this->makeCompensation();
        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 1000]));
        $this->registerYear(2026, filed: true);

        $this->assertRaises(fn () => $this->recorder()->allocate($this->alice, $compensation,$this->rows([$expense->id => 2000])), ConfirmationRequired::class);
        $this->assertSame(1000, CompensationAllocation::query()->sole()->amount);

        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 1000])); // 変更なし
        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 2000]), ['filed_year']);
        $this->assertSame(2000, CompensationAllocation::query()->sole()->amount);
    }

    public function test_deleting_a_compensation_removes_its_allocations_and_force_deleting_a_record_removes_its_rows(): void
    {
        $a = $this->createExpense();
        $b = $this->createExpense();
        $compensation = $this->makeCompensation();
        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$a->id => 1000, $b->id => 1000]));

        $b->forceDelete();
        $this->assertSame(1, $this->allocationCount());

        $this->recorder()->delete($this->alice, $compensation);
        $this->assertSame(0, $this->allocationCount());
    }

    public function test_stale_copies_cannot_break_invariants_for_the_same_compensation(): void
    {
        $a = $this->createExpense(['paid_amount' => 9000]);
        $b = $this->createExpense(['paid_amount' => 9000]);
        $x = $this->makeCompensation(['amount' => 10000]);
        $stale = Compensation::query()->findOrFail($x->id); // 10000 円の時点で読んだ別の画面のモデル

        $this->recorder()->allocate($this->alice, $x, $this->rows([$a->id => 6000]));
        // 別の画面から（古い 10000 円のまま持っているモデルで）金額を 6000 円へ下げる。
        $this->recorder()->update($this->alice, $x, ['target_year' => 2026, 'kind' => 'actual', 'amount' => 6000]);

        // 古い値（10000 円）を持つモデルでの配賦も、ロック後に読み直した 6000 円で検証される。
        $this->assertInvalid(fn () => $this->recorder()->allocate($this->alice, $stale, $this->rows([$a->id => 6000, $b->id => 3000])));
        $this->assertSame(6000, (int) CompensationAllocation::query()->sum('amount'));

        // 古いモデルで削除済みの給付を更新しても何も作られない。
        $this->recorder()->delete($this->alice, $x);
        $this->assertRaises(fn () => $this->recorder()->allocate($this->alice, $stale,$this->rows([$a->id => 100])), ModelNotFoundException::class);
        $this->assertSame(0, $this->allocationCount());
    }

    public function test_lock_order_is_owner_then_expenses_then_compensation_then_allocations(): void
    {
        $expense = $this->createExpense();
        $compensation = $this->makeCompensation();

        DB::enableQueryLog();
        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$expense->id => 1000]));
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $selects = array_values(array_filter($log, fn (string $sql): bool => str_starts_with(strtolower($sql), 'select')));
        $positions = [];
        foreach (['users', 'medical_expenses', 'compensations', 'compensation_allocations'] as $table) {
            foreach ($selects as $i => $sql) {
                if (preg_match('/\bfrom\s+[`"]?'.$table.'[`"]?\s/i', $sql) === 1 && ! isset($positions[$table])) {
                    $positions[$table] = $i;
                    if (DB::connection()->getDriverName() === 'mysql') {
                        $this->assertStringContainsString('for update', strtolower($sql), $table.' はロック付きで読む');
                    }
                }
            }
        }

        $this->assertSame(['users', 'medical_expenses', 'compensations', 'compensation_allocations'], array_keys($positions));
        $this->assertSame(array_values($positions), collect($positions)->sort()->values()->all(), '所有者 → 記録 → 給付 → 配賦 の順');
        $this->assertSame(0, $positions['users'], '最初の読み取りは所有者行');
    }

    public function test_compensation_validation_inside_the_service(): void
    {
        foreach ([
            ['target_year' => 999, 'kind' => 'actual', 'amount' => 1, 'target' => 'target_year'],
            ['target_year' => 2026, 'kind' => 'unknown', 'amount' => 1, 'target' => 'kind'],
            ['target_year' => 2026, 'kind' => 'actual', 'amount' => -1, 'target' => 'amount'],
            ['target_year' => 2026, 'kind' => 'actual', 'amount' => '12.5', 'target' => 'amount'],
        ] as $case) {
            $key = $case['target'];
            unset($case['target']);
            $this->assertInvalid(fn () => $this->recorder()->create($this->alice, $case), $key);
        }
        $this->assertSame(0, $this->alice->compensations()->count());

        $created = $this->recorder()->create($this->alice, ['target_year' => '2026', 'kind' => 'estimated', 'amount' => '0']);
        $this->assertSame(0, $created->amount);
        $this->assertNotEmpty($created->uuid);
        $this->assertSame($this->alice->id, $created->owner_id);
    }
}
