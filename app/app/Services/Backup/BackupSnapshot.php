<?php

namespace App\Services\Backup;

use App\Models\FamilyMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 所有者のデータを「数値 ID を使わず uuid で参照する」形にまとめる（バックアップの data.json と、復元時の
 * 既存データとの比較の両方に使う）。呼び出し側が所有者ロックのトランザクション内で読むこと。
 * 日時は DB の文字列をそのまま使い（Y-m-d H:i:s）、型変換による差が出ないようにする。
 */
final class BackupSnapshot
{
    /** @return array<string, list<array<string, mixed>>> receipts は画像メタデータのみ（画像本体・縮小版の項目は含まない） */
    public static function capture(User $owner): array
    {
        $id = $owner->getKey();
        $rows = static fn (string $table) => DB::table($table)->where('owner_id', $id)->orderBy('id')->get();

        $members = $rows('family_members');
        $providers = $rows('medical_providers');
        $expenses = $rows('medical_expenses');
        $compensations = $rows('compensations');

        $memberUuid = $members->pluck('uuid', 'id')->all();
        $providerUuid = $providers->pluck('uuid', 'id')->all();
        $expenseUuid = $expenses->pluck('uuid', 'id')->all();
        $compensationUuid = $compensations->pluck('uuid', 'id')->all();

        $out = [];

        $out['years'] = $rows('calendar_years')->map(fn ($r): array => [
            'year' => (int) $r->year,
            'filed_at' => self::dt($r->filed_at),
        ])->all();

        $out['family_members'] = $members->map(fn ($r): array => [
            'uuid' => strtolower((string) $r->uuid),
            'name' => (string) $r->name,
            'excel_name' => self::nullableString($r->excel_name),
            'color' => FamilyMember::displayColor((string) $r->color) ?? (string) $r->color,
            'archived_at' => self::dt($r->archived_at),
            'created_at' => self::dt($r->created_at) ?? '1970-01-01 00:00:00',
            'updated_at' => self::dt($r->updated_at) ?? '1970-01-01 00:00:00',
        ])->all();

        $out['medical_providers'] = $providers->map(fn ($r): array => [
            'uuid' => strtolower((string) $r->uuid),
            'name' => (string) $r->name,
            'excel_name' => self::nullableString($r->excel_name),
            'type' => (string) $r->type,
            'archived_at' => self::dt($r->archived_at),
            'created_at' => self::dt($r->created_at) ?? '1970-01-01 00:00:00',
            'updated_at' => self::dt($r->updated_at) ?? '1970-01-01 00:00:00',
        ])->all();

        $out['expenses'] = $expenses->map(fn ($r): array => [
            'uuid' => strtolower((string) $r->uuid),
            'family_member_uuid' => $r->family_member_id === null ? null : ($memberUuid[$r->family_member_id] ?? null),
            'medical_provider_uuid' => $r->medical_provider_id === null ? null : ($providerUuid[$r->medical_provider_id] ?? null),
            'paid_on' => $r->paid_on === null ? null : substr((string) $r->paid_on, 0, 10),
            'paid_amount' => $r->paid_amount === null ? null : (int) $r->paid_amount,
            'eligible_amount' => $r->eligible_amount === null ? null : (int) $r->eligible_amount,
            'excluded' => (bool) $r->excluded,
            'categories' => self::jsonList($r->categories),
            'notes' => self::nullableString($r->notes),
            'kind' => (string) $r->kind,
            'transit_route' => self::nullableString($r->transit_route),
            'transit_direction' => self::nullableString($r->transit_direction),
            'status' => (string) $r->status,
            'request_id' => $r->request_id === null ? null : strtolower((string) $r->request_id),
            'deleted_at' => self::dt($r->deleted_at),
            'created_at' => self::dt($r->created_at) ?? '1970-01-01 00:00:00',
            'updated_at' => self::dt($r->updated_at) ?? '1970-01-01 00:00:00',
        ])->all();

        $out['receipts'] = $rows('receipts')->map(fn ($r): array => [
            'uuid' => strtolower((string) $r->uuid),
            'expense_uuid' => $expenseUuid[$r->medical_expense_id] ?? '',
            'mime' => (string) $r->mime,
            'size' => (int) $r->size,
            'width' => (int) $r->width,
            'height' => (int) $r->height,
            'hash' => strtolower((string) $r->hash),
        ])->all();

        $out['drafts'] = $rows('receipt_drafts')->map(fn ($r): array => [
            'expense_uuid' => $expenseUuid[$r->medical_expense_id] ?? '',
            'operation_id' => strtolower((string) $r->operation_id),
            'ordinal' => (int) $r->ordinal,
            'state' => (string) $r->state,
            'receipt_uuid' => $r->receipt_uuid === null ? null : strtolower((string) $r->receipt_uuid),
            'candidates' => self::jsonAssoc($r->candidates),
            'failure_code' => self::nullableString($r->failure_code),
            'attempts' => (int) $r->attempts,
            'processed_at' => self::dt($r->processed_at),
        ])->all();

        $out['compensations'] = $compensations->map(fn ($r): array => [
            'uuid' => strtolower((string) $r->uuid),
            'target_year' => (int) $r->target_year,
            'kind' => (string) $r->kind,
            'amount' => (int) $r->amount,
            'notes' => self::nullableString($r->notes),
            'created_at' => self::dt($r->created_at) ?? '1970-01-01 00:00:00',
            'updated_at' => self::dt($r->updated_at) ?? '1970-01-01 00:00:00',
        ])->all();

        $out['allocations'] = $rows('compensation_allocations')->map(fn ($r): array => [
            'compensation_uuid' => $compensationUuid[$r->compensation_id] ?? '',
            'expense_uuid' => $expenseUuid[$r->medical_expense_id] ?? '',
            'amount' => (int) $r->amount,
        ])->all();

        $out['exports'] = $rows('excel_exports')->map(fn ($r): array => [
            'target_year' => (int) $r->target_year,
            'mode' => (string) $r->mode,
            'row_count' => (int) $r->row_count,
            'exported_at' => self::dt($r->exported_at) ?? '1970-01-01 00:00:00',
        ])->all();

        return $out;
    }

    private static function dt(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr(str_replace('T', ' ', (string) $value), 0, 19);
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /** @return list<string>|null */
    private static function jsonList(mixed $value): ?array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) && $decoded !== [] ? array_values(array_map('strval', $decoded)) : null;
    }

    /** @return array<string, mixed>|null */
    private static function jsonAssoc(mixed $value): ?array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) && $decoded !== [] ? $decoded : null;
    }
}
