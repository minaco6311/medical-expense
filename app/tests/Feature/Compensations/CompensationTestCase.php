<?php

namespace Tests\Feature\Compensations;

use App\Models\Compensation;
use App\Models\CompensationAllocation;
use App\Models\User;
use App\Services\Compensations\CompensationRecorder;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Expenses\ExpenseTestCase;

/** 補填・配賦テストの共通基盤（合成データのみ）。 */
abstract class CompensationTestCase extends ExpenseTestCase
{
    protected function recorder(): CompensationRecorder
    {
        return app(CompensationRecorder::class);
    }

    protected function makeCompensation(array $attributes = [], ?User $owner = null): Compensation
    {
        return ($owner ?? $this->alice)->compensations()->create(array_merge([
            'target_year' => 2026,
            'kind' => 'actual',
            'amount' => 5000,
        ], $attributes));
    }

    /** @param  array<int, int>  $map  記録 ID => 配賦額 */
    protected function rows(array $map): array
    {
        $rows = [];
        foreach ($map as $expenseId => $amount) {
            $rows[] = ['expense_id' => $expenseId, 'amount' => $amount];
        }

        return $rows;
    }

    protected function assertInvalid(callable $action, string $key = 'allocations'): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return;
        }
        $this->fail('ValidationException が投げられませんでした。');
    }

    /** @param  class-string<\Throwable>  $class */
    protected function assertRaises(callable $action, string $class): void
    {
        try {
            $action();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e);

            return;
        }
        $this->fail($class.' が投げられませんでした。');
    }

    protected function allocationCount(?Compensation $compensation = null): int
    {
        $query = CompensationAllocation::query();

        return $compensation === null ? $query->count() : $query->where('compensation_id', $compensation->id)->count();
    }
}
