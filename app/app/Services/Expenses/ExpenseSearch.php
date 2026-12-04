<?php

namespace App\Services\Expenses;

use App\Enums\ExpenseCategory;
use App\Enums\ExpenseKind;
use App\Enums\ExpenseStatus;
use App\Models\CalendarYear;
use App\Models\FamilyMember;
use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\User;
use App\Support\NameNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Rule;

/**
 * 一覧の検索条件（日付範囲・家族・機関・年・月・区分・対象外・下書き・フリーワード・並び順）。
 *
 * - クエリは必ず ownedBy(所有者) で始める。家族・機関の ID も所有者のものだけ受け付け、
 *   他の所有者の ID が指定された場合は検索エラーとして結果を空にする（件数や存在を推測させない）。
 * - ゴミ箱の記録は SoftDeletes により通常は含まれない（onlyTrashed=true でゴミ箱だけを対象にする）。
 * - 条件が不正な場合は errors に理由が入り、結果は空になる（誤って全件を出さない）。
 */
final class ExpenseSearch
{
    public const PER_PAGE = 25;

    public const SORTS = [
        'paid_on_desc' => ['paid_on', 'desc', '通院日が新しい順'],
        'paid_on_asc' => ['paid_on', 'asc', '通院日が古い順'],
        'paid_amount_desc' => ['paid_amount', 'desc', '支払額が大きい順'],
        'paid_amount_asc' => ['paid_amount', 'asc', '支払額が小さい順'],
    ];

    public const DEFAULT_SORT = 'paid_on_desc';

    /** @var array<string, mixed> */
    public readonly array $filters;

    public readonly MessageBag $errors;

    public readonly string $sort;

    /** @param array<string, mixed> $input */
    public function __construct(private readonly User $owner, array $input, private readonly bool $onlyTrashed = false)
    {
        $validator = Validator::make($input, [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'year' => ['nullable', 'integer', 'between:'.CalendarYear::FIRST_SUPPORTED_YEAR.','.CalendarYear::LAST_SUPPORTED_YEAR],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'family_member_id' => ['nullable', 'bail', 'integer', $this->ownedExists(FamilyMember::class)],
            'medical_provider_id' => ['nullable', 'bail', 'integer', $this->ownedExists(MedicalProvider::class)],
            'kind' => ['nullable', Rule::in(array_keys(ExpenseKind::options()))],
            'category' => ['nullable', Rule::in(ExpenseCategory::values())],
            'excluded' => ['nullable', Rule::in(['0', '1'])],
            'status' => ['nullable', Rule::in(array_keys(ExpenseStatus::options()))],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
        ], [
            'date_format' => ':attributeは YYYY-MM-DD 形式で入力してください。',
            'after_or_equal' => '終了日は開始日以降にしてください。',
            'integer' => ':attributeが正しくありません。',
            'between' => ':attributeが正しくありません。',
            'in' => ':attributeが正しくありません。',
            'max' => ':attributeは:max文字以内で入力してください。',
        ], [
            'from' => '開始日', 'to' => '終了日', 'year' => '年', 'month' => '月',
            'family_member_id' => '家族', 'medical_provider_id' => '医療機関', 'kind' => '種別',
            'category' => '区分', 'excluded' => '対象外', 'status' => '状態', 'q' => 'フリーワード', 'sort' => '並び順',
        ]);

        $this->errors = $validator->errors();

        $clean = [];
        foreach (['from', 'to', 'year', 'month', 'family_member_id', 'medical_provider_id', 'kind', 'category', 'excluded', 'status', 'q'] as $key) {
            $value = $input[$key] ?? null;
            $clean[$key] = is_string($value) || is_int($value) ? trim((string) $value) : '';
        }
        $this->filters = $clean;

        $sort = $input['sort'] ?? null;
        $this->sort = is_string($sort) && isset(self::SORTS[$sort]) ? $sort : self::DEFAULT_SORT;
    }

    public static function fromRequest(Request $request, bool $onlyTrashed = false): self
    {
        return new self($request->user(), $request->query(), $onlyTrashed);
    }

    public function hasErrors(): bool
    {
        return $this->errors->isNotEmpty();
    }

    /** @return Builder<MedicalExpense> 所有者で絞り込み済み、並び順なし（集計にも使える） */
    public function filteredQuery(): Builder
    {
        $query = MedicalExpense::query()->ownedBy($this->owner);

        if ($this->onlyTrashed) {
            $query->onlyTrashed();
        }

        if ($this->hasErrors()) {
            return $query->whereRaw('1 = 0');
        }

        $f = $this->filters;
        $paidOn = $query->qualifyColumn('paid_on');

        $query
            ->when($f['from'] !== '', fn (Builder $q) => $q->where($paidOn, '>=', $f['from']))
            ->when($f['to'] !== '', fn (Builder $q) => $q->where($paidOn, '<=', $f['to']))
            ->when($f['family_member_id'] !== '', fn (Builder $q) => $q->where($q->qualifyColumn('family_member_id'), (int) $f['family_member_id']))
            ->when($f['medical_provider_id'] !== '', fn (Builder $q) => $q->where($q->qualifyColumn('medical_provider_id'), (int) $f['medical_provider_id']))
            ->when($f['kind'] !== '', fn (Builder $q) => $q->where($q->qualifyColumn('kind'), $f['kind']))
            ->when($f['status'] !== '', fn (Builder $q) => $q->where($q->qualifyColumn('status'), $f['status']))
            ->when($f['excluded'] !== '', fn (Builder $q) => $q->where($q->qualifyColumn('excluded'), $f['excluded'] === '1'));

        if ($f['year'] !== '') {
            $year = (int) $f['year'];
            $query->where($paidOn, '>=', sprintf('%04d-01-01', $year))
                ->where($paidOn, '<=', sprintf('%04d-12-31', $year));
        }

        if ($f['month'] !== '') {
            // 年が指定されていない場合のみ「どの年でもその月」。年指定時は範囲をその月に絞る。
            if ($f['year'] !== '') {
                $year = (int) $f['year'];
                $month = (int) $f['month'];
                $first = sprintf('%04d-%02d-01', $year, $month);
                $last = date('Y-m-t', (int) strtotime($first));
                $query->where($paidOn, '>=', $first)->where($paidOn, '<=', $last);
            } else {
                $query->whereMonth($paidOn, (int) $f['month']);
            }
        }

        if ($f['category'] !== '') {
            // JSON 配列の要素一致。MySQL / SQLite 共通で動くよう、区分は固定の語彙なので "値" を含むか確認する。
            $query->where($query->qualifyColumn('categories'), 'like', '%"'.$f['category'].'"%');
        }

        if ($f['q'] !== '') {
            $this->applyFreeWord($query, $f['q']);
        }

        return $query;
    }

    /** @return Builder<MedicalExpense> */
    public function query(): Builder
    {
        [$column, $direction] = self::SORTS[$this->sort];

        return $this->filteredQuery()
            ->with(['familyMember', 'medicalProvider'])
            ->orderBy($this->qualified($column), $direction)
            ->orderBy($this->qualified('id'), $direction);
    }

    /** @return array{count: int, paid: int, eligible: int} 絞り込み結果の合計（所有者・ゴミ箱除外は filteredQuery と同じ） */
    public function totals(): array
    {
        $row = $this->filteredQuery()
            ->toBase()
            ->selectRaw('count(*) as aggregate_count, coalesce(sum(paid_amount), 0) as paid_sum, coalesce(sum(eligible_amount), 0) as eligible_sum')
            ->first();

        return [
            'count' => (int) $row->aggregate_count,
            'paid' => (int) $row->paid_sum,
            'eligible' => (int) $row->eligible_sum,
        ];
    }

    /** 検索フォームを再表示するための現在の条件（空は除く）。 */
    public function activeFilters(): array
    {
        return array_filter($this->filters, fn (string $v): bool => $v !== '');
    }

    private function applyFreeWord(Builder $query, string $term): void
    {
        $clean = NameNormalizer::clean($term);
        $normalized = NameNormalizer::normalize($term);
        $escape = NameNormalizer::LIKE_ESCAPE;
        $notes = $query->qualifyColumn('notes');
        $route = $query->qualifyColumn('transit_route');

        $memberIds = FamilyMember::query()->ownedBy($this->owner)
            ->whereRaw("normalized_name like ? escape '{$escape}'", [NameNormalizer::containsPattern($normalized)])
            ->select('id');
        $providerIds = MedicalProvider::query()->ownedBy($this->owner)
            ->whereRaw("normalized_name like ? escape '{$escape}'", [NameNormalizer::containsPattern($normalized)])
            ->select('id');

        $query->where(function (Builder $q) use ($clean, $escape, $notes, $route, $memberIds, $providerIds): void {
            $pattern = NameNormalizer::containsPattern($clean);
            $q->whereRaw("{$notes} like ? escape '{$escape}'", [$pattern])
                ->orWhereRaw("{$route} like ? escape '{$escape}'", [$pattern])
                ->orWhereIn($q->qualifyColumn('family_member_id'), $memberIds)
                ->orWhereIn($q->qualifyColumn('medical_provider_id'), $providerIds);
        });
    }

    private function qualified(string $column): string
    {
        return (new MedicalExpense)->qualifyColumn($column);
    }

    /** 所有者の ID のみ許可（アーカイブ済みは過去記録の検索のため許可）。 */
    private function ownedExists(string $modelClass): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($modelClass): void {
            if (! $modelClass::query()->ownedBy($this->owner)->whereKey((int) $value)->exists()) {
                $fail(':attributeが正しくありません。');
            }
        };
    }
}
