<?php

namespace App\Services\Reports;

use App\Enums\ExpenseCategory;
use App\Enums\ExpenseStatus;
use App\Models\FamilyMember;
use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\User;
use App\Services\Compensations\CompensationReport;
use App\Services\Expenses\ExpenseSearch;
use Illuminate\Support\MessageBag;

/**
 * 差引対象医療費の集計（読み取り専用）。画面と次工程の Excel 出力はこのサービスの結果だけを使う。
 *
 * 対象は「所有者の確定済み・ゴミ箱でない記録」だけ。絞り込みは ExpenseSearch、記録ごとの
 * 対象額・適用補填・差引は CompensationReport::forYear() をそのまま使う（配賦の上限は記録単位）。
 *
 * 金額の用語（円の整数）:
 *  - paid        支払総額
 *  - eligible    対象額（対象外は 0）
 *  - excluded    対象外額（支払総額 − 対象額）
 *  - applied     適用補填（min(対象額, 配賦額)）。applied_actual / applied_estimated に内訳
 *  - net         差引対象医療費（対象額 − 適用補填）
 *  - 年の補填実額・見込額（recorded_actual / recorded_estimated）は給付の登録額で、絞り込みの影響を受けない
 *
 * 区分別(by_category)は複数区分の記録が各区分に重複して入る。totals は記録を 1 回ずつ数える。
 */
class ExpenseSummary
{
    private const AMOUNTS = ['paid', 'eligible', 'excluded', 'allocated_actual', 'allocated_estimated', 'applied', 'applied_actual', 'applied_estimated', 'net'];

    public function __construct(private readonly CompensationReport $compensations) {}

    /**
     * @param  array<string, mixed>  $filters  year（必須）, month, family_member_id, medical_provider_id, category
     * @return array<string, mixed>
     */
    public function summarize(User $owner, int $year, array $filters = []): array
    {
        $input = ['year' => $year, 'status' => ExpenseStatus::Confirmed->value];
        foreach (['month', 'family_member_id', 'medical_provider_id', 'category'] as $key) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $input[$key] = $filters[$key];
            }
        }

        $search = new ExpenseSearch($owner, $input);
        $report = $this->compensations->forYear($owner, $year);
        $byId = [];
        foreach ($report['records'] as $row) {
            $byId[$row['expense']->getKey()] = $row;
        }

        $expenses = $search->hasErrors()
            ? collect()
            : $search->filteredQuery()->orderBy('paid_on')->orderBy('id')->get();

        $rows = [];
        $totals = self::zero();
        $months = [];
        foreach (range(1, 12) as $m) {
            $months[$m] = self::zero() + ['month' => $m, 'family_net' => []];
        }
        $byFamily = $byProvider = $byPair = $byCategory = [];

        /** @var MedicalExpense $expense */
        foreach ($expenses as $expense) {
            $r = $byId[$expense->getKey()] ?? null;
            if ($r === null || $expense->paid_on === null) {
                continue;
            }
            $paid = (int) ($expense->paid_amount ?? 0);
            $row = [
                'expense' => $expense,
                'paid' => $paid,
                'eligible' => $r['eligible'],
                'excluded' => max($paid - $r['eligible'], 0),
                'allocated_actual' => $r['allocated_actual'],
                'allocated_estimated' => $r['allocated_estimated'],
                'applied' => $r['applied'],
                'applied_actual' => $r['applied_actual'],
                'applied_estimated' => $r['applied_estimated'],
                'net' => $r['net'],
            ];
            $rows[] = $row;

            self::add($totals, $row);
            $month = $expense->paid_on->month;
            $memberId = (int) $expense->family_member_id;
            self::add($months[$month], $row);
            $months[$month]['family_net'][$memberId] = ($months[$month]['family_net'][$memberId] ?? 0) + $row['net'];
            self::add($byFamily[(int) $expense->family_member_id], $row);
            self::add($byProvider[(int) $expense->medical_provider_id], $row);
            self::add($byPair[(int) $expense->family_member_id.':'.(int) $expense->medical_provider_id], $row);
            foreach ($expense->categories ?: ['none'] as $category) {
                self::add($byCategory[$category], $row);
            }
        }

        $members = FamilyMember::query()->ownedBy($owner)->get(['id', 'name', 'color'])->keyBy('id');
        $memberNames = $members->pluck('name', 'id');
        $providerNames = MedicalProvider::query()->ownedBy($owner)->pluck('name', 'id');
        $categoryLabels = ExpenseCategory::options() + ['none' => '区分なし'];

        $family = $this->named($byFamily, 'family_member_id', $memberNames, '家族未設定');
        foreach ($family as &$row) {
            $row['family_color'] = $members->get($row['family_member_id'])?->color;
        }
        unset($row);

        foreach ($months as &$month) {
            ksort($month['family_net']);
            $month['family_net'] = array_map(
                fn (int $id, int $net): array => [
                    'name' => $members->get($id)?->name ?? '家族未設定',
                    'color' => FamilyMember::displayColor($members->get($id)?->color),
                    'net' => $net,
                ],
                array_keys($month['family_net']),
                array_values($month['family_net']),
            );
        }
        unset($month);
        $provider = $this->named($byProvider, 'medical_provider_id', $providerNames, '機関未設定');
        $pairs = [];
        foreach ($byPair as $key => $sums) {
            [$f, $p] = array_map('intval', explode(':', $key));
            $pairs[] = $sums + [
                'family_member_id' => $f, 'family_member' => $memberNames[$f] ?? '家族未設定',
                'family_color' => $members->get($f)?->color,
                'medical_provider_id' => $p, 'medical_provider' => $providerNames[$p] ?? '機関未設定',
            ];
        }
        usort($pairs, fn (array $a, array $b): int => [$a['family_member_id'], $a['medical_provider_id']] <=> [$b['family_member_id'], $b['medical_provider_id']]);

        $categories = [];
        foreach ($categoryLabels as $value => $label) {
            if (isset($byCategory[$value])) {
                $categories[] = $byCategory[$value] + ['category' => $value, 'label' => $label];
            }
        }

        $maxNet = max(array_column($months, 'net') ?: [0]);
        $maxEligible = max(array_column($months, 'eligible') ?: [0]);

        return [
            'year' => $year,
            'filters' => $search->activeFilters(),
            'errors' => $search->hasErrors() ? $search->errors : new MessageBag,
            'records' => $rows,
            'totals' => $totals + [
                'recorded_actual' => $report['totals']['recorded_actual'],
                'recorded_estimated' => $report['totals']['recorded_estimated'],
            ],
            'by_family' => $family,
            'by_provider' => $provider,
            'by_family_provider' => $pairs,
            'by_category' => $categories,
            'category_overlap_note' => '区分別は複数区分の記録が各区分に重複して含まれます。年間の合計は記録を1回ずつ数えます。',
            'by_month' => array_values($months),
            'chart_max' => ['eligible' => $maxEligible, 'net' => $maxNet],
            // 補填の警告（無効・未配賦）。集計は常に表示し、Excel 出力に引き継ぐ。
            'compensation' => [
                'blockers' => $report['blockers'],
                'stale' => $report['stale'],
                'can_export' => $report['can_export'],
                'includes_estimated' => $report['includes_estimated'],
                'unallocated_total' => $report['totals']['unallocated_total'],
                'stale_total' => $report['totals']['stale_total'],
            ],
        ];
    }

    /** 未確認（下書き）の件数。通院日なしも含む。年は通院日の年、通院日なしは常に数える。 */
    public function unconfirmed(User $owner, int $year): array
    {
        $paidOn = 'paid_on';
        $base = MedicalExpense::query()->ownedBy($owner)->where('status', ExpenseStatus::Draft->value);
        $undated = (clone $base)->whereNull($paidOn)->count();
        $dated = (clone $base)->whereBetween($paidOn, [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)])->count();

        return ['total' => $dated + $undated, 'dated' => $dated, 'undated' => $undated];
    }

    /** @return array<string, int> */
    private static function zero(): array
    {
        return array_fill_keys(['count', ...self::AMOUNTS], 0);
    }

    /** @param array<string, int>|null $bucket */
    private static function add(?array &$bucket, array $row): void
    {
        $bucket ??= self::zero();
        $bucket['count']++;
        foreach (self::AMOUNTS as $k) {
            $bucket[$k] += $row[$k];
        }
    }

    /** @return list<array<string, mixed>> */
    private function named(array $groups, string $idKey, $names, string $fallback): array
    {
        $out = [];
        foreach ($groups as $id => $sums) {
            $out[] = $sums + [$idKey => $id, 'name' => $names[$id] ?? $fallback];
        }
        usort($out, fn (array $a, array $b): int => $a[$idKey] <=> $b[$idKey]);

        return $out;
    }
}
