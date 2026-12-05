<?php

namespace App\Services\Compensations;

use App\Enums\CompensationKind;
use App\Enums\ExpenseStatus;
use App\Models\Compensation;
use App\Models\CompensationAllocation;
use App\Models\MedicalExpense;
use App\Models\User;

/**
 * 年度ごとの補填の集計（読み取り専用）。後続の集計画面・Excel 出力はこのサービスの結果だけを使う。
 *
 * 用語（金額は円の整数）:
 *  - 対象額(eligible)   : 確定記録の控除対象額（対象外は 0）
 *  - 配賦額(allocated)  : その記録に配賦された給付の合計（実額 + 見込額）
 *  - 適用額(applied)    : min(対象額, 配賦額)。記録単位で計算し、超過を他の記録へ流用しない
 *  - 超過(excess)       : 配賦額 − 適用額
 *  - 差引(net)          : 対象額 − 適用額（記録ごと）。合計が net_total
 *  - Excel 用補填       : 適用額の合計（excel_amount）
 *  - 実補填             : 有効な記録への実額の配賦合計（actual_compensation。適用額での頭打ちはしない）
 *  - 未配賦(unallocated): 給付額 − その給付の配賦合計
 *
 * 配賦先が下書き・ゴミ箱・年違い・対象外になった配賦は適用額に含めず、出力前の確認対象にする。
 * 給付が一部でも未配賦なら canExport() は false（出力ブロック）。見込額は区別して合計する（出力は可能だが印を付ける）。
 */
class CompensationReport
{
    public static function applied(int $eligible, int $allocated): int
    {
        return min(max($eligible, 0), max($allocated, 0));
    }

    /**
     * @return array{
     *   year: int,
     *   compensations: list<array<string, mixed>>,
     *   records: list<array<string, mixed>>,
     *   stale: list<array<string, mixed>>,
     *   totals: array<string, int>,
     *   blockers: list<string>,
     *   can_export: bool,
     *   includes_estimated: bool,
     * }
     */
    public function forYear(User $owner, int $year): array
    {
        $compensations = Compensation::query()->ownedBy($owner)->where('target_year', $year)->orderBy('id')->get();
        $allocations = $compensations->isEmpty()
            ? collect()
            : CompensationAllocation::query()->ownedBy($owner)->whereIn('compensation_id', $compensations->modelKeys())->orderBy('id')->get();

        $expenses = MedicalExpense::query()->ownedBy($owner)
            ->where('status', ExpenseStatus::Confirmed->value)
            ->whereBetween('paid_on', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)])
            ->orderBy('paid_on')->orderBy('id')
            ->get()
            ->keyBy('id');

        $kindOf = $compensations->mapWithKeys(fn (Compensation $c): array => [$c->getKey() => $c->kind]);

        // 有効な配賦（確定・ゴミ箱でない・同じ年の記録）と、無効な配賦に分ける。
        $actual = [];
        $estimated = [];
        $stale = [];
        foreach ($allocations as $row) {
            $expense = $expenses->get($row->medical_expense_id);
            if ($expense === null || $expense->excluded || $expense->eligible_amount <= 0) {
                $stale[] = ['compensation_id' => $row->compensation_id, 'medical_expense_id' => $row->medical_expense_id, 'amount' => $row->amount];

                continue;
            }
            if ($kindOf[$row->compensation_id] === CompensationKind::Actual) {
                $actual[$row->medical_expense_id] = ($actual[$row->medical_expense_id] ?? 0) + $row->amount;
            } else {
                $estimated[$row->medical_expense_id] = ($estimated[$row->medical_expense_id] ?? 0) + $row->amount;
            }
        }

        $records = [];
        $totals = [
            'eligible_total' => 0, 'allocated_total' => 0, 'applied_total' => 0, 'excess_total' => 0, 'net_total' => 0,
            'excel_amount' => 0, 'actual_compensation' => 0, 'estimated_compensation' => 0,
            'applied_actual' => 0, 'applied_estimated' => 0, 'unallocated_total' => 0, 'stale_total' => 0,
            'recorded_actual' => 0, 'recorded_estimated' => 0,
        ];
        foreach ($expenses as $id => $expense) {
            $eligible = $expense->excluded ? 0 : (int) ($expense->eligible_amount ?? 0);
            $a = $actual[$id] ?? 0;
            $e = $estimated[$id] ?? 0;
            $applied = self::applied($eligible, $a + $e);
            $appliedActual = self::applied($eligible, $a);

            $records[] = [
                'expense' => $expense,
                'eligible' => $eligible,
                'allocated_actual' => $a,
                'allocated_estimated' => $e,
                'allocated' => $a + $e,
                'applied' => $applied,
                'applied_actual' => $appliedActual,
                'applied_estimated' => $applied - $appliedActual,
                'excess' => $a + $e - $applied,
                'net' => $eligible - $applied,
            ];

            $totals['eligible_total'] += $eligible;
            $totals['allocated_total'] += $a + $e;
            $totals['applied_total'] += $applied;
            $totals['excess_total'] += $a + $e - $applied;
            $totals['net_total'] += $eligible - $applied;
            $totals['actual_compensation'] += $a;
            $totals['estimated_compensation'] += $e;
            $totals['applied_actual'] += $appliedActual;
            $totals['applied_estimated'] += $applied - $appliedActual;
        }
        $totals['excel_amount'] = $totals['applied_total'];
        $totals['stale_total'] = array_sum(array_column($stale, 'amount'));

        $allocatedBy = $allocations->groupBy('compensation_id')->map(fn ($rows): int => (int) $rows->sum('amount'));
        $lines = [];
        $blockers = [];
        foreach ($compensations as $compensation) {
            $allocated = (int) ($allocatedBy[$compensation->getKey()] ?? 0);
            $unallocated = $compensation->amount - $allocated;
            $state = $allocated === 0 ? 'unallocated' : ($unallocated > 0 ? 'partial' : 'full');
            $lines[] = ['compensation' => $compensation, 'allocated' => $allocated, 'unallocated' => $unallocated, 'state' => $state];
            $totals['unallocated_total'] += $unallocated;
            $recorded = $compensation->kind === CompensationKind::Actual ? 'recorded_actual' : 'recorded_estimated';
            $totals[$recorded] += $compensation->amount;

            $name = '給付 #'.$compensation->getKey().'（'.$compensation->kind->label().' '.number_format($compensation->amount).'円）';
            if ($compensation->amount > 0 && $state === 'unallocated') {
                $blockers[] = $name.'は未配賦です。';
            } elseif ($state === 'partial') {
                $blockers[] = $name.'は一部のみ配賦されています（未配賦 '.number_format($unallocated).'円）。';
            }
        }
        if ($stale !== []) {
            $blockers[] = '下書き・ゴミ箱・年度違い・対象外などの記録への配賦が '.count($stale).' 件（'.number_format($totals['stale_total']).'円）あります。配賦を見直してください。';
        }

        return [
            'year' => $year,
            'compensations' => $lines,
            'records' => $records,
            'stale' => $stale,
            'totals' => $totals,
            'blockers' => $blockers,
            'can_export' => $blockers === [],
            'includes_estimated' => $totals['applied_estimated'] > 0,
        ];
    }
}
