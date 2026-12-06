<?php

namespace App\Services\Expenses;

use App\Models\CalendarYear;
use App\Models\MedicalExpense;
use App\Models\Receipt;
use App\Models\ReceiptDeletion;
use App\Models\User;
use App\Services\Receipts\ReceiptPurger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * 医療費・交通費の永続化。すべての書き込みはここを通す。
 *
 * - トランザクション内で最初に所有者（users）の行をロックする。同じ所有者の保存・削除・復元・
 *   将来の画像添付・配賦処理が直列化され、年度の申告済み判定や request_id の重複判定が競合しない。
 *   （SQLite では lockForUpdate は無視されるが、書き込みが直列なので結果は同じ。）
 * - 確認が必要な操作（0円・1,000万円以上の金額、申告済み年度の変更・削除・復元、確定削除）は、
 *   ロック内で判定し、確認が無ければ ConfirmationRequired を投げて何も書き込まない。
 * - 年度は「元の通院日の年」と「移動先（新しい通院日）の年」の両方を確認する。
 *
 * 後工程の画像・配賦サービスは、この ExpenseRecorder に処理を追加するか、
 * 同じ lockOwner() のトランザクション内から MedicalExpense を更新すること。
 */
class ExpenseRecorder
{
    /** この金額以上は確認が必要（0円も確認対象）。 */
    public const LARGE_AMOUNT = 10_000_000;

    /**
     * @param  array<string, mixed>  $attributes  ExpenseFormValidator が返した項目
     * @param  list<string>  $confirmed  確認済みのキー（amount / filed_year）
     * @return array{0: MedicalExpense, 1: bool} [記録, 新規に作成したか（false = 同じ request_id の既存記録）]
     */
    public function create(User $owner, array $attributes, ?string $requestId = null, array $confirmed = []): array
    {
        return DB::transaction(function () use ($owner, $attributes, $requestId, $confirmed): array {
            $this->lockOwner($owner);

            if ($requestId !== null) {
                $existing = MedicalExpense::withTrashed()->ownedBy($owner)->where('request_id', $requestId)->first();
                if ($existing !== null) {
                    return [$existing, false];
                }
            }

            $this->assertConfirmed(
                $owner,
                $confirmed,
                '登録',
                [self::yearOf($attributes['paid_on'] ?? null)],
                $attributes['paid_amount'] ?? null,
                otherNeeds: $this->duplicateConfirmation($owner, null, $attributes, $confirmed),
            );

            $expense = $owner->medicalExpenses()->make($attributes);
            if ($requestId !== null) {
                $expense->forceFill(['request_id' => $requestId]);
            }
            $expense->save();

            return [$expense, true];
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $confirmed
     */
    public function update(User $owner, MedicalExpense $expense, array $attributes, array $confirmed = []): MedicalExpense
    {
        return DB::transaction(function () use ($owner, $expense, $attributes, $confirmed): MedicalExpense {
            $this->lockOwner($owner);

            $fresh = MedicalExpense::query()->ownedBy($owner)->lockForUpdate()->findOrFail($expense->getKey());

            $newPaid = $attributes['paid_amount'] ?? null;
            $amountChanged = $newPaid !== $fresh->paid_amount;

            $this->assertConfirmed(
                $owner,
                $confirmed,
                '変更',
                [$fresh->year(), self::yearOf($attributes['paid_on'] ?? null)],
                $amountChanged ? $newPaid : null,
                otherNeeds: $this->duplicateConfirmation($owner, $fresh, $attributes, $confirmed),
            );

            $fresh->fill($attributes)->save();

            return $fresh;
        });
    }

    /** ゴミ箱へ移す（論理削除）。 */
    public function trash(User $owner, MedicalExpense $expense, array $confirmed = [], bool $draftOnly = false): void
    {
        $this->trashRecords($owner, [$expense->getKey()], $confirmed, $draftOnly);
    }

    /**
     * @param  list<int>  $expenseIds
     * @param  list<string>  $confirmed
     */
    public function trashRecords(User $owner, array $expenseIds, array $confirmed, bool $draftOnly): void
    {
        DB::transaction(function () use ($owner, $expenseIds, $confirmed, $draftOnly): void {
            $this->lockOwner($owner);

            $records = MedicalExpense::query()->ownedBy($owner)->whereKey($expenseIds)
                ->when($draftOnly, fn ($query) => $query->where('status', 'draft'))
                ->orderBy('id')->lockForUpdate()->get();
            if ($records->count() !== count($expenseIds)) {
                throw (new ModelNotFoundException)->setModel(MedicalExpense::class, $expenseIds);
            }
            $this->assertConfirmed($owner, $confirmed, '削除', $records->map(fn (MedicalExpense $expense) => $expense->year())->all());

            foreach ($records as $expense) {
                $expense->delete();
            }
        });
    }

    public function restore(User $owner, MedicalExpense $expense, array $confirmed = []): MedicalExpense
    {
        return DB::transaction(function () use ($owner, $expense, $confirmed): MedicalExpense {
            $this->lockOwner($owner);

            $fresh = MedicalExpense::onlyTrashed()->ownedBy($owner)->lockForUpdate()->findOrFail($expense->getKey());
            $this->assertConfirmed($owner, $confirmed, '復元', [$fresh->year()]);

            $fresh->restore();

            return $fresh;
        });
    }

    /**
     * ゴミ箱の記録を完全に削除する（元に戻せない）。確認（force_delete）が無ければ実行しない。
     * 領収書画像は同じトランザクションで削除待ちに移し、DB 確定後にファイルを削除する。
     */
    public function forceDelete(User $owner, MedicalExpense $expense, array $confirmed = []): void
    {
        $keys = DB::transaction(function () use ($owner, $expense, $confirmed): array {
            $this->lockOwner($owner);

            $fresh = MedicalExpense::onlyTrashed()->ownedBy($owner)->lockForUpdate()->findOrFail($expense->getKey());
            $this->assertConfirmed($owner, $confirmed, '完全に削除', [$fresh->year()], null, requireForceDelete: true);

            // 画像は DB の削除と同じトランザクションで削除待ちへ移す（ファイルの削除は DB 確定後）。
            $keys = [];
            $receipt = Receipt::query()->where('owner_id', $owner->getKey())->where('medical_expense_id', $fresh->getKey())->first();
            if ($receipt !== null) {
                $keys = [$receipt->storage_key, $receipt->preview_key];
                foreach ($keys as $key) {
                    ReceiptDeletion::schedule($owner->getKey(), $key);
                }
                $receipt->delete();
            }

            $fresh->forceDelete();

            return $keys;
        });

        app(ReceiptPurger::class)->purgeAfterCommit($owner->getKey(), $keys);
    }

    /**
     * 所有者ロック・記録のロック・申告済み年度の確認を済ませてから $callback を同じトランザクションで実行する。
     * 画像など、記録に紐づく子データの変更はここを通す（ロック順は常に 所有者 → 記録 → 子）。
     *
     * @template T
     *
     * @param  list<string>  $confirmed
     * @param  callable(MedicalExpense): T  $callback
     * @return T
     */
    public function withLockedExpense(User $owner, MedicalExpense $expense, string $action, array $confirmed, callable $callback): mixed
    {
        return DB::transaction(function () use ($owner, $expense, $action, $confirmed, $callback): mixed {
            $this->lockOwner($owner);

            $fresh = MedicalExpense::query()->ownedBy($owner)->lockForUpdate()->findOrFail($expense->getKey());
            $this->assertConfirmed($owner, $confirmed, $action, [$fresh->year()]);

            return $callback($fresh);
        });
    }

    /** 所有者行のロック。MedicalExpense を書き込む処理は必ずトランザクション内でこれを最初に呼ぶ。 */
    public function lockOwner(User $owner): void
    {
        User::query()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();
    }

    public static function isUnusualAmount(?int $amount): bool
    {
        return $amount !== null && ($amount === 0 || $amount >= self::LARGE_AMOUNT);
    }

    private function duplicateConfirmation(User $owner, ?MedicalExpense $expense, array $attributes, array $confirmed): array
    {
        if (($attributes['status'] ?? null) !== 'confirmed' || in_array('duplicate', $confirmed, true)) {
            return [];
        }

        if ($expense !== null && ! $expense->isDraft()
            && ($attributes['family_member_id'] ?? null) === $expense->family_member_id
            && ($attributes['medical_provider_id'] ?? null) === $expense->medical_provider_id
            && ($attributes['paid_on'] ?? null) === $expense->paid_on?->format('Y-m-d')
            && ($attributes['paid_amount'] ?? null) === $expense->paid_amount) {
            return [];
        }

        $warnings = app(DuplicateExpenses::class)->warnings(
            $owner,
            $expense,
            $attributes,
            checkImage: $expense?->isDraft() ?? false,
        );

        return $warnings === [] ? [] : ['duplicate' => implode(' ', $warnings).'別件であることを確認してください。'];
    }

    /**
     * @param  list<string>  $confirmed
     * @param  list<int|null>  $years  影響を受ける年度（元の年・移動先の年）
     */
    private function assertConfirmed(
        User $owner,
        array $confirmed,
        string $action,
        array $years,
        ?int $amountToCheck = null,
        bool $requireForceDelete = false,
        array $otherNeeds = [],
    ): void {
        $needs = $otherNeeds;

        if ($requireForceDelete && ! in_array('force_delete', $confirmed, true)) {
            $needs['force_delete'] = 'この記録を完全に削除します。元に戻すことはできません。';
        }

        if (self::isUnusualAmount($amountToCheck) && ! in_array('amount', $confirmed, true)) {
            $needs['amount'] = $amountToCheck === 0
                ? '支払額が0円です。金額に誤りがないか確認してください。'
                : '支払額が'.number_format(self::LARGE_AMOUNT).'円以上です。金額に誤りがないか確認してください。';
        }

        $years = array_values(array_unique(array_filter($years, fn ($y) => $y !== null)));
        if ($years !== [] && ! in_array('filed_year', $confirmed, true)) {
            $filed = CalendarYear::query()->ownedBy($owner)
                ->whereIn('year', $years)
                ->whereNotNull('filed_at')
                ->orderBy('year')
                ->pluck('year')
                ->all();

            if ($filed !== []) {
                $needs['filed_year'] = '申告済みの年度（'.implode('年・', $filed).'年）の記録を'.$action.'します。申告内容に影響しないか確認してください。';
            }
        }

        if ($needs !== []) {
            throw new ConfirmationRequired($needs);
        }
    }

    private static function yearOf(mixed $date): ?int
    {
        return is_string($date) && preg_match('/^(\d{4})-\d{2}-\d{2}$/', $date, $m) === 1 ? (int) $m[1] : null;
    }
}
