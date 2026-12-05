<?php

namespace App\Services\Compensations;

use App\Enums\CompensationKind;
use App\Enums\ExpenseStatus;
use App\Models\CalendarYear;
use App\Models\Compensation;
use App\Models\CompensationAllocation;
use App\Models\MedicalExpense;
use App\Models\User;
use App\Services\Expenses\ConfirmationRequired;
use App\Services\Expenses\ExpenseRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 補填（給付）と配賦の永続化。すべての書き込みはここを通す。
 *
 * ロック順（ExpenseRecorder と同じ「所有者が最初」）:
 *   所有者(users) → 記録(medical_expenses, id 昇順) → 給付(compensations) → 配賦(compensation_allocations)
 * 所有者行を最初にロックするので、同じ所有者の記録の保存・削除・復元、給付の登録・編集・配賦の更新は直列化される。
 * 以降のロックは常にこの順序で取り、逆順にはしない（SQLite では lockForUpdate は無視されるが、書き込みが直列なので結果は同じ）。
 * 検証はすべてロック取得後にデータベースから読み直した値で行う（呼び出し側が持つモデルの古い値は信用しない）。
 *
 * 配賦の規則:
 *  - 給付の対象年 = 記録の年（通院日の年）。確定済みでゴミ箱に無い記録だけが対象。
 *  - 同じ記録を 1 回の更新に 2 回含めない（DB 側も 給付×記録 で一意）。
 *  - 配賦合計は給付額以下。配賦額 > 対象額 は許す（超過は他の記録へ流用しない。適用額は集計側で min を取る）。
 *  - 対象外・対象額 0 円の記録へは配賦できない。自動配賦はしない。
 *  - allocate() は「この給付の配賦の全体」を置き換える。渡さなかった既存の配賦は解除される。
 *  - 申告済み年度は 既存の年・新しい年 の両方で確認（filed_year）が無ければ何も書かない。
 */
class CompensationRecorder
{
    public const MAX_AMOUNT = 999_999_999;

    public const MAX_NOTES_LENGTH = 2000;

    public function __construct(private readonly ExpenseRecorder $expenses) {}

    /**
     * @param  array<string, mixed>  $attributes  target_year / kind / amount / notes
     * @param  list<string>  $confirmed
     */
    public function create(User $owner, array $attributes, array $confirmed = []): Compensation
    {
        $values = $this->validated($attributes);

        return DB::transaction(function () use ($owner, $values, $confirmed): Compensation {
            $this->expenses->lockOwner($owner);
            $this->assertFiledConfirmed($owner, [$values['target_year']], '登録', $confirmed);

            $compensation = $owner->compensations()->make($values);
            $compensation->save();

            return $compensation;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $confirmed
     */
    public function update(User $owner, Compensation $compensation, array $attributes, array $confirmed = []): Compensation
    {
        $values = $this->validated($attributes);

        return DB::transaction(function () use ($owner, $compensation, $values, $confirmed): Compensation {
            $this->expenses->lockOwner($owner);
            $fresh = $this->lockCompensation($owner, $compensation);

            $allocations = $this->allocationsOf($owner, $fresh);
            if ($allocations->isNotEmpty() && $values['target_year'] !== $fresh->target_year) {
                $this->fail('target_year', '配賦済みの給付の対象年は変更できません。先に配賦を解除してください。');
            }
            $allocated = (int) $allocations->sum('amount');
            if ($values['amount'] < $allocated) {
                $this->fail('amount', '金額が配賦済みの合計（'.number_format($allocated).'円）より小さくなっています。先に配賦を減らしてください。');
            }

            $this->assertFiledConfirmed($owner, [$fresh->target_year, $values['target_year']], '変更', $confirmed);

            $fresh->fill($values)->save();

            return $fresh;
        });
    }

    /** 給付を削除する（配賦も同時に消える）。 */
    public function delete(User $owner, Compensation $compensation, array $confirmed = []): void
    {
        DB::transaction(function () use ($owner, $compensation, $confirmed): void {
            $this->expenses->lockOwner($owner);
            $fresh = $this->lockCompensation($owner, $compensation);

            $this->assertFiledConfirmed($owner, [$fresh->target_year], '削除', $confirmed);

            CompensationAllocation::query()->ownedBy($owner)->where('compensation_id', $fresh->getKey())->delete();
            $fresh->delete();
        });
    }

    /**
     * この給付の配賦を $rows の内容に置き換える。
     *
     * @param  list<array{expense_id: int|string, amount: int|string}>  $rows  配賦額 0 は「配賦なし」（行は作らない）
     * @param  list<string>  $confirmed
     */
    public function allocate(User $owner, Compensation $compensation, array $rows, array $confirmed = []): Compensation
    {
        $wanted = $this->parseRows($rows);

        return DB::transaction(function () use ($owner, $compensation, $wanted, $confirmed): Compensation {
            $this->expenses->lockOwner($owner);

            // 記録 → 給付 の順（id 昇順）。他の所有者の記録は ownedBy で見えないので「存在しない」と同じ扱いになる。
            $ids = array_keys($wanted);
            sort($ids);
            $expenses = $ids === []
                ? collect()
                : MedicalExpense::withTrashed()->ownedBy($owner)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $fresh = $this->lockCompensation($owner, $compensation);

            if ($expenses->count() !== count($ids)) {
                $this->fail('allocations', '配賦できない記録が含まれています。');
            }

            foreach ($wanted as $expenseId => $amount) {
                $this->assertAllocatable($fresh, $expenses[$expenseId], $amount);
            }

            $total = array_sum($wanted);
            if ($total > $fresh->amount) {
                $this->fail('allocations', '配賦の合計（'.number_format($total).'円）が給付額（'.number_format($fresh->amount).'円）を超えています。');
            }

            $existing = $this->allocationsOf($owner, $fresh)->keyBy('medical_expense_id');
            $positive = array_filter($wanted, static fn (int $amount): bool => $amount > 0);

            $toDelete = $existing->filter(static fn (CompensationAllocation $row): bool => ! isset($positive[$row->medical_expense_id]));
            $toUpdate = $existing->filter(static fn (CompensationAllocation $row): bool => isset($positive[$row->medical_expense_id]) && $positive[$row->medical_expense_id] !== $row->amount);
            $toInsert = array_diff_key($positive, $existing->all());

            if ($toDelete->isNotEmpty() || $toUpdate->isNotEmpty() || $toInsert !== []) {
                $this->assertFiledConfirmed($owner, [$fresh->target_year], '配賦を更新', $confirmed);
            }

            foreach ($toDelete as $row) {
                $row->delete();
            }
            foreach ($toUpdate as $row) {
                $row->forceFill(['amount' => $positive[$row->medical_expense_id]])->save();
            }
            foreach ($toInsert as $expenseId => $amount) {
                (new CompensationAllocation)->forceFill([
                    'owner_id' => $owner->getKey(),
                    'compensation_id' => $fresh->getKey(),
                    'medical_expense_id' => $expenseId,
                    'amount' => $amount,
                ])->save();
            }

            return $fresh;
        });
    }

    /** 配賦先として有効か（確定・ゴミ箱でない・年が一致・対象額あり）。 */
    private function assertAllocatable(Compensation $compensation, MedicalExpense $expense, int $amount): void
    {
        if ($expense->trashed()) {
            $this->fail('allocations', 'ゴミ箱の記録には配賦できません（記録 #'.$expense->getKey().'）。');
        }
        if ($expense->status !== ExpenseStatus::Confirmed) {
            $this->fail('allocations', '下書きの記録には配賦できません（記録 #'.$expense->getKey().'）。');
        }
        if ($expense->year() !== $compensation->target_year) {
            $this->fail('allocations', '給付の対象年（'.$compensation->target_year.'年）と記録の年が一致しません（記録 #'.$expense->getKey().'）。');
        }
        if ($amount > 0 && ($expense->excluded || ($expense->eligible_amount ?? 0) <= 0)) {
            $this->fail('allocations', '対象外または対象額が0円の記録には配賦できません（記録 #'.$expense->getKey().'）。');
        }
    }

    /**
     * @param  list<array{expense_id: int|string, amount: int|string}>  $rows
     * @return array<int, int> 記録 ID => 配賦額
     */
    private function parseRows(array $rows): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            $expenseId = self::toNonNegativeInt($row['expense_id'] ?? null);
            $amount = self::toNonNegativeInt($row['amount'] ?? null);
            if ($expenseId === null || $expenseId < 1 || $amount === null || $amount > self::MAX_AMOUNT) {
                $this->fail('allocations', '配賦額は0円以上の整数で入力してください。');
            }
            if (array_key_exists($expenseId, $wanted)) {
                $this->fail('allocations', '同じ記録に二重に配賦することはできません（記録 #'.$expenseId.'）。');
            }
            $wanted[$expenseId] = $amount;
        }

        return $wanted;
    }

    /** @return array{target_year: int, kind: string, amount: int, notes: string|null} */
    private function validated(array $attributes): array
    {
        $year = self::toNonNegativeInt($attributes['target_year'] ?? null);
        if ($year === null || $year < CalendarYear::FIRST_SUPPORTED_YEAR || $year > CalendarYear::LAST_SUPPORTED_YEAR) {
            $this->fail('target_year', '対象年は'.CalendarYear::FIRST_SUPPORTED_YEAR.'〜'.CalendarYear::LAST_SUPPORTED_YEAR.'の西暦で入力してください。');
        }

        $kind = is_string($attributes['kind'] ?? null) ? CompensationKind::tryFrom($attributes['kind']) : null;
        if ($kind === null) {
            $this->fail('kind', '種別（実額・見込額）を選んでください。');
        }

        $amount = self::toNonNegativeInt($attributes['amount'] ?? null);
        if ($amount === null || $amount > self::MAX_AMOUNT) {
            $this->fail('amount', '金額は0円以上'.number_format(self::MAX_AMOUNT).'円以下の整数で入力してください。');
        }

        $notes = $attributes['notes'] ?? null;
        if ($notes !== null && (! is_string($notes) || mb_strlen($notes) > self::MAX_NOTES_LENGTH)) {
            $this->fail('notes', '備考は'.self::MAX_NOTES_LENGTH.'文字以内で入力してください。');
        }

        return ['target_year' => $year, 'kind' => $kind->value, 'amount' => $amount, 'notes' => $notes];
    }

    private function lockCompensation(User $owner, Compensation $compensation): Compensation
    {
        return Compensation::query()->ownedBy($owner)->lockForUpdate()->findOrFail($compensation->getKey());
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, CompensationAllocation> */
    private function allocationsOf(User $owner, Compensation $compensation)
    {
        return CompensationAllocation::query()->ownedBy($owner)
            ->where('compensation_id', $compensation->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * 申告済み年度の確認。年度は 既存・新規 の両方を渡す。確認（filed_year）が無ければ何も書かずに止める。
     *
     * @param  list<int>  $years
     * @param  list<string>  $confirmed
     */
    private function assertFiledConfirmed(User $owner, array $years, string $action, array $confirmed): void
    {
        if (in_array('filed_year', $confirmed, true)) {
            return;
        }

        $filed = CalendarYear::query()->ownedBy($owner)
            ->whereIn('year', array_values(array_unique($years)))
            ->whereNotNull('filed_at')
            ->orderBy('year')
            ->pluck('year')
            ->all();

        if ($filed !== []) {
            throw new ConfirmationRequired([
                'filed_year' => '申告済みの年度（'.implode('年・', $filed).'年）の補填を'.$action.'します。申告内容に影響しないか確認してください。',
            ]);
        }
    }

    private static function toNonNegativeInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\d{1,10}$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
