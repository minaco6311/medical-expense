<?php

namespace App\Services\Backup;

use App\Models\User;

/**
 * 検証済みのバックアップと、所有者の現在のデータを照合して「復元計画」を作る（DB は変更しない）。
 *
 * - uuid（年度は年、配賦・下書きなどは対応する記録の uuid）で一致するものは、内容が同じならスキップ、
 *   違えば「競合」として報告する。黙って上書きすることはない。競合が 1 件でもあれば復元は実行されない。
 * - 一致しないものは新規として追加する。
 * - fingerprint は「バックアップの中身 + 計画」のハッシュ。確認後にデータが変わったかの判定に使う。
 */
final class BackupPlanner
{
    public const LABELS = [
        'years' => '年度',
        'family_members' => '家族',
        'medical_providers' => '医療機関・支払先',
        'expenses' => '医療費・交通費の記録',
        'receipts' => '領収書の画像',
        'drafts' => '取り込みの下書き情報',
        'compensations' => '補填（給付）',
        'allocations' => '補填の配賦',
        'exports' => 'Excel 出力の履歴',
    ];

    /**
     * @param  array<string, list<array<string, mixed>>>  $backup  BackupPayload::validate 済み
     * @param  array<string, list<array<string, mixed>>>  $local  BackupSnapshot::capture
     * @return array{counts: array<string, array{new: int, same: int, conflict: int}>, new: array<string, list<array<string, mixed>>>, conflicts: list<string>, conflict_total: int, filed_years: list<int>, trashed: int, fingerprint: string}
     */
    public function plan(array $backup, array $local, string $backupDigest): array
    {
        $new = array_fill_keys(BackupPayload::SECTIONS, []);
        $counts = [];
        $conflicts = [];
        foreach (BackupPayload::SECTIONS as $section) {
            $counts[$section] = ['new' => 0, 'same' => 0, 'conflict' => 0];
        }

        $mark = function (string $section, string $result, ?array $row = null, ?string $message = null) use (&$new, &$counts, &$conflicts): void {
            $counts[$section][$result]++;
            if ($result === 'new' && $row !== null) {
                $new[$section][] = $row;
            }
            if ($result === 'conflict') {
                $conflicts[] = self::LABELS[$section].'：'.$message;
            }
        };

        $index = static fn (array $rows, callable $key): array => array_combine(array_map($key, $rows), $rows) ?: [];
        $same = static fn (array $a, array $b, array $fields): bool => array_map(fn ($f) => $a[$f] ?? null, $fields) === array_map(fn ($f) => $b[$f] ?? null, $fields);

        // 年度
        $localYears = $index($local['years'], fn ($r) => $r['year']);
        foreach ($backup['years'] as $row) {
            $existing = $localYears[$row['year']] ?? null;
            if ($existing === null) {
                $mark('years', 'new', $row);
            } elseif (($existing['filed_at'] !== null) === ($row['filed_at'] !== null)) {
                $mark('years', 'same');
            } else {
                $mark('years', 'conflict', null, "{$row['year']}年の申告済みの設定が現在と異なります。");
            }
        }

        // 家族・医療機関
        foreach (['family_members' => ['name', 'excel_name', 'color'], 'medical_providers' => ['name', 'excel_name', 'type']] as $section => $fields) {
            $byUuid = $index($local[$section], fn ($r) => $r['uuid']);
            foreach ($backup[$section] as $row) {
                $existing = $byUuid[$row['uuid']] ?? null;
                if ($existing === null) {
                    $mark($section, 'new', $row);
                } elseif ($same($existing, $row, $fields) && ($existing['archived_at'] !== null) === ($row['archived_at'] !== null)) {
                    $mark($section, 'same');
                } else {
                    $mark($section, 'conflict', null, '「'.$row['name'].'」の内容が現在と異なります。');
                }
            }
        }

        // 記録
        $expenseFields = ['family_member_uuid', 'medical_provider_uuid', 'paid_on', 'paid_amount', 'eligible_amount', 'excluded', 'categories',
            'notes', 'kind', 'transit_route', 'transit_direction', 'status', 'request_id'];
        $localExpenses = $index($local['expenses'], fn ($r) => $r['uuid']);
        $localRequests = [];
        foreach ($local['expenses'] as $r) {
            if ($r['request_id'] !== null) {
                $localRequests[$r['request_id']] = $r['uuid'];
            }
        }
        $trashed = 0;
        foreach ($backup['expenses'] as $row) {
            $existing = $localExpenses[$row['uuid']] ?? null;
            $label = self::expenseLabel($row);
            if ($existing !== null) {
                $identical = $same($existing, $row, $expenseFields) && ($existing['deleted_at'] !== null) === ($row['deleted_at'] !== null);
                $mark('expenses', $identical ? 'same' : 'conflict', null, "{$label}の内容が現在と異なります。");
            } elseif ($row['request_id'] !== null && isset($localRequests[$row['request_id']])) {
                $mark('expenses', 'conflict', null, "{$label}の登録識別子が、現在の別の記録と重複しています。");
            } else {
                $mark('expenses', 'new', $row);
                $trashed += $row['deleted_at'] !== null ? 1 : 0;
            }
        }

        // 領収書の画像（記録 1 件につき 1 枚）
        $localReceipts = $index($local['receipts'], fn ($r) => $r['expense_uuid']);
        $localReceiptUuids = $index($local['receipts'], fn ($r) => $r['uuid']);
        foreach ($backup['receipts'] as $row) {
            $existing = $localReceipts[$row['expense_uuid']] ?? null;
            if ($existing !== null) {
                $mark('receipts', $existing['uuid'] === $row['uuid'] && hash_equals($existing['hash'], $row['hash']) ? 'same' : 'conflict', null, '記録に既にある別の領収書の画像と一致しません。');
            } elseif (isset($localReceiptUuids[$row['uuid']])) {
                $mark('receipts', 'conflict', null, '同じ識別子の画像が現在の別の記録に付いています。');
            } else {
                $mark('receipts', 'new', $row);
            }
        }

        // 下書き情報（OCR の作業状態）
        $localDrafts = $index($local['drafts'], fn ($r) => $r['expense_uuid']);
        $localOperations = $index($local['drafts'], fn ($r) => $r['operation_id'].'|'.$r['ordinal']);
        foreach ($backup['drafts'] as $row) {
            $existing = $localDrafts[$row['expense_uuid']] ?? null;
            if ($existing !== null) {
                $mark('drafts', $existing['operation_id'] === $row['operation_id'] && $existing['ordinal'] === $row['ordinal'] ? 'same' : 'conflict', null, '記録に既にある別の取り込み情報と一致しません。');
            } elseif (isset($localOperations[$row['operation_id'].'|'.$row['ordinal']])) {
                $mark('drafts', 'conflict', null, '取り込みの操作識別子が現在の別の記録と重複しています。');
            } else {
                $mark('drafts', 'new', $row);
            }
        }

        // 補填
        $localComps = $index($local['compensations'], fn ($r) => $r['uuid']);
        foreach ($backup['compensations'] as $row) {
            $existing = $localComps[$row['uuid']] ?? null;
            if ($existing === null) {
                $mark('compensations', 'new', $row);
            } else {
                $mark('compensations', $same($existing, $row, ['target_year', 'kind', 'amount', 'notes']) ? 'same' : 'conflict', null, "{$row['target_year']}年の補填の内容が現在と異なります。");
            }
        }

        // 配賦（合計が給付額を超えないことも確認）
        $localAllocs = $index($local['allocations'], fn ($r) => $r['compensation_uuid'].'|'.$r['expense_uuid']);
        $totals = [];
        foreach ($local['allocations'] as $r) {
            $totals[$r['compensation_uuid']] = ($totals[$r['compensation_uuid']] ?? 0) + $r['amount'];
        }
        $amounts = $index(array_merge($local['compensations'], $backup['compensations']), fn ($r) => $r['uuid']);
        foreach ($backup['allocations'] as $row) {
            $existing = $localAllocs[$row['compensation_uuid'].'|'.$row['expense_uuid']] ?? null;
            if ($existing !== null) {
                $mark('allocations', $existing['amount'] === $row['amount'] ? 'same' : 'conflict', null, '配賦額が現在と異なります。');
            } else {
                $totals[$row['compensation_uuid']] = ($totals[$row['compensation_uuid']] ?? 0) + $row['amount'];
                if ($totals[$row['compensation_uuid']] > ($localComps[$row['compensation_uuid']]['amount'] ?? $amounts[$row['compensation_uuid']]['amount'])) {
                    $mark('allocations', 'conflict', null, '追加すると配賦の合計が給付額を超えます。');
                } else {
                    $mark('allocations', 'new', $row);
                }
            }
        }

        // 出力履歴
        $exportKey = static fn (array $r): string => $r['target_year'].'|'.$r['mode'].'|'.$r['row_count'].'|'.$r['exported_at'];
        $localExports = array_count_values(array_map($exportKey, $local['exports']));
        foreach ($backup['exports'] as $row) {
            $key = $exportKey($row);
            if (($localExports[$key] ?? 0) > 0) {
                $localExports[$key]--;
                $mark('exports', 'same');
            } else {
                $mark('exports', 'new', $row);
            }
        }

        // 追加によって影響を受ける、現在「申告済み」の年度
        $filed = [];
        foreach ($local['years'] as $y) {
            if ($y['filed_at'] !== null) {
                $filed[$y['year']] = true;
            }
        }
        $affected = [];
        foreach ($new['expenses'] as $e) {
            if ($e['paid_on'] !== null) {
                $affected[(int) substr($e['paid_on'], 0, 4)] = true;
            }
        }
        foreach ($new['compensations'] as $c) {
            $affected[$c['target_year']] = true;
        }
        foreach ($new['allocations'] as $a) {
            $affected[$amounts[$a['compensation_uuid']]['target_year']] = true;
        }
        $filedYears = array_values(array_filter(array_keys($affected), fn ($y) => isset($filed[$y])));
        sort($filedYears);

        $identity = [];
        foreach ($new as $section => $rows) {
            $identity[$section] = array_map(fn ($r) => md5(json_encode($r)), $rows);
        }

        return [
            'counts' => $counts,
            'new' => $new,
            'conflicts' => array_slice($conflicts, 0, 100),
            'conflict_total' => count($conflicts),
            'filed_years' => $filedYears,
            'trashed' => $trashed,
            'fingerprint' => hash('sha256', json_encode([$backupDigest, $identity, $conflicts, $filedYears])),
        ];
    }

    /** @param array<string, mixed> $row */
    private static function expenseLabel(array $row): string
    {
        $date = $row['paid_on'] ?? '日付未入力';
        $amount = $row['paid_amount'] === null ? '金額未入力' : number_format($row['paid_amount']).'円';

        return "記録（{$date}・{$amount}）";
    }
}
