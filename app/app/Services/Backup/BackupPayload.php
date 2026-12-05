<?php

namespace App\Services\Backup;

use App\Models\FamilyMember;

/**
 * data.json の厳密な検証。未知の項目・型違い・範囲外・重複・存在しない参照・不整合はすべて拒否する。
 * 数値の ID は一切受け付けない（参照は uuid だけ）。結果は正規化済みの同じ形で返す。
 */
final class BackupPayload
{
    public const SECTIONS = ['years', 'family_members', 'medical_providers', 'expenses', 'receipts', 'drafts', 'compensations', 'allocations', 'exports'];

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    private const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const TIMESTAMPS = ['created_at' => 'dt', 'updated_at' => 'dt'];

    private const SPECS = [
        'years' => ['year' => 'int:1000:9999', 'filed_at' => 'dt?'],
        'family_members' => [
            'uuid' => 'uuid', 'name' => 'str:100', 'excel_name' => 'str?:255', 'color' => 'color', 'archived_at' => 'dt?',
        ] + self::TIMESTAMPS,
        'medical_providers' => [
            'uuid' => 'uuid', 'name' => 'str:100', 'excel_name' => 'str?:255', 'type' => 'enum:hospital,dental,pharmacy,care,transit,other', 'archived_at' => 'dt?',
        ] + self::TIMESTAMPS,
        'expenses' => [
            'uuid' => 'uuid', 'family_member_uuid' => 'uuid?', 'medical_provider_uuid' => 'uuid?', 'paid_on' => 'date?',
            'paid_amount' => 'int?:0:999999999', 'eligible_amount' => 'int?:0:999999999', 'excluded' => 'bool',
            'categories' => 'cats?', 'notes' => 'text?:1000', 'kind' => 'enum:medical,transit', 'transit_route' => 'str?:255',
            'transit_direction' => 'enum?:one_way,round_trip', 'status' => 'enum:draft,confirmed', 'request_id' => 'uuid?',
            'deleted_at' => 'dt?',
        ] + self::TIMESTAMPS,
        'receipts' => [
            'uuid' => 'uuid', 'expense_uuid' => 'uuid', 'mime' => 'enum:image/jpeg,image/png,image/webp', 'size' => 'int:1:2147483647',
            'width' => 'int:1:100000', 'height' => 'int:1:100000', 'hash' => 'hex64', 'preview_size' => 'int:1:2147483647',
            'preview_hash' => 'hex64', 'full_entry' => 'entry', 'preview_entry' => 'entry',
        ],
        'drafts' => [
            'expense_uuid' => 'uuid', 'operation_id' => 'uuid', 'ordinal' => 'int:0:65535', 'state' => 'enum:pending,processing,failed,completed',
            'receipt_uuid' => 'uuid?', 'candidates' => 'cands?', 'failure_code' => 'str?:20', 'attempts' => 'int:0:65535', 'processed_at' => 'dt?',
        ],
        'compensations' => [
            'uuid' => 'uuid', 'target_year' => 'int:1000:9999', 'kind' => 'enum:actual,estimated', 'amount' => 'int:0:999999999', 'notes' => 'text?:2000',
        ] + self::TIMESTAMPS,
        'allocations' => ['compensation_uuid' => 'uuid', 'expense_uuid' => 'uuid', 'amount' => 'int:0:999999999'],
        'exports' => ['target_year' => 'int:1000:9999', 'mode' => 'enum:summary,details', 'row_count' => 'int:0:65535', 'exported_at' => 'dt'],
    ];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, list<array<string, mixed>>>
     */
    public static function validate(array $data): array
    {
        $keys = array_keys($data);
        sort($keys);
        $expected = self::SECTIONS;
        sort($expected);
        if ($keys !== $expected) {
            throw BackupException::invalid();
        }

        $max = (int) config('backup.max_records');
        $out = [];
        foreach (self::SPECS as $section => $spec) {
            $rows = $data[$section];
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > $max) {
                throw BackupException::invalid();
            }
            $out[$section] = array_map(fn ($row): array => self::row($row, $spec), $rows);
        }

        self::relations($out);

        return $out;
    }

    /** @param array<string, list<array<string, mixed>>> $d */
    private static function relations(array $d): void
    {
        $unique = static function (array $rows, callable $key): array {
            $seen = [];
            foreach ($rows as $row) {
                $k = $key($row);
                if (isset($seen[$k])) {
                    throw BackupException::invalid();
                }
                $seen[$k] = $row;
            }

            return $seen;
        };

        $unique($d['years'], fn ($r) => $r['year']);
        $members = $unique($d['family_members'], fn ($r) => $r['uuid']);
        $providers = $unique($d['medical_providers'], fn ($r) => $r['uuid']);
        $expenses = $unique($d['expenses'], fn ($r) => $r['uuid']);
        $compensations = $unique($d['compensations'], fn ($r) => $r['uuid']);
        $unique(array_filter($d['expenses'], fn ($r) => $r['request_id'] !== null), fn ($r) => $r['request_id']);

        foreach ($d['expenses'] as $e) {
            if (($e['family_member_uuid'] !== null && ! isset($members[$e['family_member_uuid']]))
                || ($e['medical_provider_uuid'] !== null && ! isset($providers[$e['medical_provider_uuid']]))
                || ($e['paid_amount'] !== null && $e['eligible_amount'] !== null && $e['eligible_amount'] > $e['paid_amount'])
                || ($e['kind'] === 'medical' && ($e['transit_route'] !== null || $e['transit_direction'] !== null))
                || ($e['excluded'] && $e['eligible_amount'] !== null && $e['eligible_amount'] !== 0)) {
                throw BackupException::invalid();
            }
        }

        $unique($d['receipts'], fn ($r) => $r['uuid']);
        $unique($d['receipts'], fn ($r) => $r['expense_uuid']);
        $entries = [];
        foreach ($d['receipts'] as $r) {
            $maxPixels = (int) config('receipts.max_pixels');
            if (! isset($expenses[$r['expense_uuid']])
                || $r['width'] * $r['height'] > $maxPixels
                || $r['size'] > (int) config('receipts.max_bytes')
                || $r['preview_size'] > (int) config('receipts.max_bytes')
                || preg_match('#\Aimages/full/\d{6}\.'.self::MIMES[$r['mime']].'\z#', $r['full_entry']) !== 1
                || preg_match('#\Aimages/preview/\d{6}\.jpg\z#', $r['preview_entry']) !== 1) {
                throw BackupException::invalid();
            }
            foreach ([$r['full_entry'], $r['preview_entry']] as $entry) {
                if (isset($entries[$entry])) {
                    throw BackupException::invalid();
                }
                $entries[$entry] = true;
            }
        }

        $unique($d['drafts'], fn ($r) => $r['expense_uuid']);
        $unique($d['drafts'], fn ($r) => $r['operation_id'].'|'.$r['ordinal']);
        foreach ($d['drafts'] as $r) {
            if (! isset($expenses[$r['expense_uuid']])) {
                throw BackupException::invalid();
            }
        }

        $unique($d['allocations'], fn ($r) => $r['compensation_uuid'].'|'.$r['expense_uuid']);
        $totals = [];
        foreach ($d['allocations'] as $r) {
            if (! isset($compensations[$r['compensation_uuid']], $expenses[$r['expense_uuid']])) {
                throw BackupException::invalid();
            }
            $totals[$r['compensation_uuid']] = ($totals[$r['compensation_uuid']] ?? 0) + $r['amount'];
            if ($totals[$r['compensation_uuid']] > $compensations[$r['compensation_uuid']]['amount']) {
                throw BackupException::invalid();
            }
        }
    }

    /**
     * @param  array<string, string>  $spec
     * @return array<string, mixed>
     */
    private static function row(mixed $row, array $spec): array
    {
        if (! is_array($row) || array_is_list($row) && $row !== []) {
            throw BackupException::invalid();
        }

        $have = array_keys($row);
        $want = array_keys($spec);
        sort($have);
        sort($want);
        if ($have !== $want) {
            throw BackupException::invalid();
        }

        $out = [];
        foreach ($spec as $field => $type) {
            $out[$field] = self::value($row[$field], $type);
        }

        return $out;
    }

    private static function value(mixed $value, string $type): mixed
    {
        [$name, $arg] = array_pad(explode(':', $type, 2), 2, null);
        $nullable = str_ends_with($name, '?');
        $name = rtrim($name, '?');

        if ($value === null) {
            return $nullable ? null : throw BackupException::invalid();
        }

        $bad = static fn (): never => throw BackupException::invalid();

        return match ($name) {
            'uuid' => is_string($value) && preg_match(self::UUID, strtolower($value)) === 1 ? strtolower($value) : $bad(),
            'hex64' => is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1 ? $value : $bad(),
            'color' => is_string($value) ? (FamilyMember::displayColor($value) ?? $bad()) : $bad(),
            'entry' => is_string($value) && strlen($value) <= 40 ? $value : $bad(),
            'bool' => is_bool($value) ? $value : $bad(),
            'int' => self::int($value, (string) $arg) ?? $bad(),
            'str' => self::string($value, (int) $arg, false) ?? $bad(),
            'text' => self::string($value, (int) $arg, true) ?? $bad(),
            'enum' => is_string($value) && in_array($value, explode(',', (string) $arg), true) ? $value : $bad(),
            'date' => is_string($value) && self::validDate($value) ? $value : $bad(),
            'dt' => is_string($value) && self::validDateTime($value) ? $value : $bad(),
            'cats' => self::categories($value) ?? $bad(),
            'cands' => self::candidates($value) ?? $bad(),
            default => $bad(),
        };
    }

    private static function int(mixed $value, string $range): ?int
    {
        [$min, $max] = array_map('intval', explode(':', $range));

        return is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }

    private static function string(mixed $value, int $max, bool $multiline): ?string
    {
        if (! is_string($value) || $value === '' || mb_strlen($value) > $max || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $pattern = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/\p{Cc}/u';

        return preg_match($pattern, $value) === 1 ? null : $value;
    }

    private static function validDate(string $value): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) === 1
            && (int) $m[1] >= 1000 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function validDateTime(string $value): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2}) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/', $value, $m) === 1
            && (int) $m[1] >= 1000 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @return list<string>|null */
    private static function categories(mixed $value): ?array
    {
        $allowed = ['treatment', 'medicine', 'care', 'other'];
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > count($allowed)) {
            return null;
        }
        foreach ($value as $c) {
            if (! is_string($c) || ! in_array($c, $allowed, true)) {
                return null;
            }
        }

        return count(array_unique($value)) === count($value) ? $value : null;
    }

    /** @return array<string, list<string|int>|string|bool>|null */
    private static function candidates(mixed $value): ?array
    {
        $preferredFields = ['preferred_date' => 'date', 'preferred_category' => 'category'];
        $metadata = $preferredFields + ['amount_requires_review' => 'amount'];
        $fields = ['provider', 'patient', 'date', 'amount', 'category', ...array_keys($metadata)];
        if (! is_array($value) || array_is_list($value) || array_diff(array_keys($value), $fields) !== []) {
            return null;
        }
        foreach (array_diff_key($value, $metadata) as $list) {
            if (! is_array($list) || ! array_is_list($list) || count($list) > 50) {
                return null;
            }
            foreach ($list as $item) {
                if (! (is_int($item) || (is_string($item) && mb_strlen($item) <= 255))) {
                    return null;
                }
            }
        }

        if (array_key_exists('amount_requires_review', $value)
            && ($value['amount_requires_review'] !== true || count($value['amount'] ?? []) !== 1
                || ! is_int($value['amount'][0]) || $value['amount'][0] < 0 || $value['amount'][0] > 999_999_999)) {
            return null;
        }
        $categories = $value['category'] ?? [];
        if ($categories !== [] && self::categories($categories) === null) {
            return null;
        }
        foreach ($preferredFields as $field => $list) {
            if (array_key_exists($field, $value)
                && (! is_string($value[$field]) || ! in_array($value[$field], $value[$list] ?? [], true))) {
                return null;
            }
        }
        if (isset($value['preferred_date']) && ! self::validDate($value['preferred_date'])) {
            return null;
        }

        return $value;
    }
}
