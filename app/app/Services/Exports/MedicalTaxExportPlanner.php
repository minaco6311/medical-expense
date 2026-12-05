<?php

namespace App\Services\Exports;

use App\Enums\ExpenseCategory;
use App\Models\FamilyMember;
use App\Models\MedicalProvider;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Reports\ExpenseSummary;

/**
 * Excel 出力の内容と事前確認の数字（読み取り専用）。画面の確認とダウンロードは同じ plan() の結果を使い、
 * fingerprint が変わっていれば「プレビュー後に変更された」として止める。
 *
 * 出力対象は ExpenseSummary の records（確定・ゴミ箱でない記録）のうち控除対象外に指定されていないもの。
 * まとめ(summary)は 家族ID×機関ID で束ね、区分は和集合、日付は全記録が同じ日のときだけ入れ、
 * 補填は記録ごとに上限（対象額）を適用してから合算する。明細(details)は 1 記録 1 行。
 */
final class MedicalTaxExportPlanner
{
    public const MODES = ['summary' => 'まとめ（家族×医療機関）', 'details' => '明細（1記録1行）'];

    public const MAX_ROWS = MedicalTaxWorkbook::LAST_ROW - MedicalTaxWorkbook::FIRST_ROW + 1;

    public const MAX_AMOUNT = 999_999_999;

    public const FAMILY_MAX = 10;

    public const PROVIDER_MAX = 20;

    public function __construct(private readonly ExpenseSummary $summary) {}

    /**
     * @return array{year: int, mode: string, rows: list<array<string, mixed>>, stops: list<string>, figures: array<string, int>, fingerprint: string}
     */
    public function plan(User $owner, int $year, string $mode): array
    {
        $mode = array_key_exists($mode, self::MODES) ? $mode : 'summary';
        $data = $this->summary->summarize($owner, $year);
        $members = FamilyMember::query()->ownedBy($owner)->get()->keyBy('id');
        $providers = MedicalProvider::query()->ownedBy($owner)->get()->keyBy('id');

        $stops = [];
        $items = [];
        $excludedCount = 0;
        $excludedAmount = 0;
        $excess = 0;
        $seen = [];
        foreach ($data['records'] as $r) {
            $e = $r['expense'];
            $excludedAmount += $r['excluded'];
            $excess += max($r['allocated_actual'] + $r['allocated_estimated'] - $r['applied'], 0);
            $key = $e->family_member_id.'|'.$e->medical_provider_id.'|'.$e->paid_on?->format('Y-m-d').'|'.$e->paid_amount;
            $seen[$key] = ($seen[$key] ?? 0) + 1;

            if ($e->excluded) {
                $excludedCount++;

                continue;
            }
            $member = $members->get($e->family_member_id);
            $provider = $providers->get($e->medical_provider_id);
            if ($member === null || $provider === null) {
                $stops['unset'] = '家族または医療機関が未設定の記録があります。記録を直してください。';

                continue;
            }
            $items[] = [
                'family_id' => $member->getKey(), 'provider_id' => $provider->getKey(),
                'family' => $member->excelLabel(), 'provider' => $provider->excelLabel(),
                'categories' => $e->categories ?? [],
                'amount' => $r['eligible'], 'applied' => $r['applied'],
                'date' => $e->paid_on->format('Y/m/d'),
            ];
        }

        $rows = $mode === 'details' ? array_map(fn (array $i): array => $this->row($i), $items) : $this->grouped($items);

        foreach ($rows as $row) {
            foreach ([['family', self::FAMILY_MAX, '家族'], ['provider', self::PROVIDER_MAX, '医療機関']] as [$field, $max, $label]) {
                $name = $row[$field];
                if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $name) === 1 || ! mb_check_encoding($name, 'UTF-8')) {
                    $stops['chars:'.$name] = $label.'の名称に使えない文字が含まれています（'.$name.'）。';
                } elseif ($name === '' || mb_strlen($name) > $max) {
                    $stops['len:'.$field.$name] = 'Excel用の'.$label.'名は1〜'.$max.'文字にしてください（'.$name.'・'.mb_strlen($name).'文字）。Excel用名称を設定してください。';
                }
            }
            if ($row['amount'] > self::MAX_AMOUNT || $row['applied'] > self::MAX_AMOUNT) {
                $stops['amount:'.$row['family'].$row['provider']] = '1行の金額が'.number_format(self::MAX_AMOUNT).'円を超えています（'.$row['family'].'・'.$row['provider'].'）。';
            }
        }
        if ($rows === []) {
            $stops['empty'] = '出力できる確定済みの記録がありません。';
        }
        if (count($rows) > self::MAX_ROWS) {
            $stops['rows'] = '出力が'.self::MAX_ROWS.'行を超えています（'.count($rows).'行）。まとめ出力への切り替えや対象記録の確認をしてください。';
        }
        foreach ($data['compensation']['blockers'] as $i => $blocker) {
            $stops['comp'.$i] = '補填が確定していません: '.$blocker;
        }

        $eligible = array_sum(array_column($items, 'amount'));
        $applied = array_sum(array_column($items, 'applied'));
        $includesEstimated = $data['compensation']['includes_estimated'];
        $duplicateImages = Receipt::query()->ownedBy($owner)
            ->whereHas('medicalExpense', fn ($query) => $query
                ->where('status', 'confirmed')->whereBetween('paid_on', ["$year-01-01", "$year-12-31"]))
            ->groupBy('hash')->havingRaw('COUNT(*) > 1')->pluck('hash')->count();
        $figures = [
            'records' => count($items),
            'rows' => count($rows),
            'eligible' => $eligible,
            'applied' => $applied,
            'net' => $eligible - $applied,
            'unconfirmed' => $this->summary->unconfirmed($owner, $year)['total'],
            'excluded_count' => $excludedCount,
            'excluded_amount' => $excludedAmount,
            'duplicates' => count(array_filter($seen, fn (int $n): bool => $n > 1)),
            'duplicate_images' => $duplicateImages,
            'unallocated' => $data['compensation']['unallocated_total'],
            'excess' => $excess,
        ];
        $stops = array_values($stops);

        return [
            'year' => $year,
            'mode' => $mode,
            'rows' => $rows,
            'stops' => $stops,
            'figures' => $figures,
            'includes_estimated' => $includesEstimated,
            'fingerprint' => hash_hmac('sha256', json_encode(
                [$owner->getKey(), $year, $mode, $rows, $stops, $figures, $includesEstimated],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ), (string) config('app.key')),
        ];
    }

    /** @param  array<string, mixed>  $i */
    private function row(array $i): array
    {
        return [
            'family' => $i['family'], 'provider' => $i['provider'],
            'categories' => array_values(array_intersect(ExpenseCategory::values(), $i['categories'])),
            'amount' => $i['amount'], 'applied' => $i['applied'], 'date' => $i['date'],
        ];
    }

    /** @param  list<array<string, mixed>>  $items */
    private function grouped(array $items): array
    {
        $groups = [];
        foreach ($items as $i) {
            $key = $i['family_id'].':'.$i['provider_id'];
            $g = $groups[$key] ??= [
                'family_id' => $i['family_id'], 'provider_id' => $i['provider_id'],
                'family' => $i['family'], 'provider' => $i['provider'],
                'categories' => [], 'amount' => 0, 'applied' => 0, 'dates' => [],
            ];
            $g['categories'] = array_merge($g['categories'], $i['categories']);
            $g['amount'] += $i['amount'];
            $g['applied'] += $i['applied'];
            $g['dates'][$i['date']] = true;
            $groups[$key] = $g;
        }
        uasort($groups, fn (array $a, array $b): int => [$a['family_id'], $a['provider_id']] <=> [$b['family_id'], $b['provider_id']]);

        return array_values(array_map(fn (array $g): array => $this->row($g + ['date' => count($g['dates']) === 1 ? array_key_first($g['dates']) : null]), $groups));
    }
}
