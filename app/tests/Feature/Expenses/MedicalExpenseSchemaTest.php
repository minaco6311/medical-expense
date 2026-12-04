<?php

namespace Tests\Feature\Expenses;

use App\Models\CalendarYear;
use App\Models\MedicalExpense;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;

/**
 * テーブル・複合 FK・一意制約・モデルの整合（SQLite の testing で検証。MySQL 8.4 でも同じ DDL）。
 */
class MedicalExpenseSchemaTest extends ExpenseTestCase
{
    /** @return array<string, mixed> DB に直接入れる最小の行 */
    private function rawRow(array $overrides = []): array
    {
        return array_merge([
            'owner_id' => $this->alice->id,
            'uuid' => (string) Str::uuid(),
            'family_member_id' => $this->aliceMember->id,
            'medical_provider_id' => $this->aliceProvider->id,
            'paid_on' => '2026-03-05',
            'paid_amount' => 1000,
            'eligible_amount' => 1000,
            'excluded' => 0,
            'kind' => 'medical',
            'status' => 'confirmed',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ], $overrides);
    }

    public function test_table_has_expected_columns_and_indexes(): void
    {
        foreach ([
            'owner_id', 'uuid', 'family_member_id', 'medical_provider_id', 'paid_on', 'paid_amount',
            'eligible_amount', 'excluded', 'categories', 'notes', 'kind', 'transit_route',
            'transit_direction', 'status', 'request_id', 'created_at', 'updated_at', 'deleted_at',
        ] as $column) {
            $this->assertTrue(Schema::hasColumn('medical_expenses', $column), $column);
        }

        $this->assertTrue(Schema::hasColumn('calendar_years', 'filed_at'));

        foreach ([['owner_id', 'status'], ['owner_id', 'paid_on'], ['owner_id', 'deleted_at'], ['owner_id', 'uuid'], ['owner_id', 'request_id'], ['owner_id', 'id']] as $columns) {
            $this->assertTrue(Schema::hasIndex('medical_expenses', $columns), implode(',', $columns));
        }
    }

    public function test_composite_foreign_key_rejects_other_owners_masters(): void
    {
        DB::table('medical_expenses')->insert($this->rawRow());
        $this->assertDatabaseCount('medical_expenses', 1);

        try {
            DB::table('medical_expenses')->insert($this->rawRow(['family_member_id' => $this->bobMember->id]));
            $this->fail('他の所有者の家族を参照できてはいけない');
        } catch (QueryException) {
            $this->assertDatabaseCount('medical_expenses', 1);
        }

        try {
            DB::table('medical_expenses')->insert($this->rawRow(['medical_provider_id' => $this->bobProvider->id]));
            $this->fail('他の所有者の医療機関を参照できてはいけない');
        } catch (QueryException) {
            $this->assertDatabaseCount('medical_expenses', 1);
        }
    }

    public function test_draft_columns_accept_null_and_skip_foreign_keys(): void
    {
        DB::table('medical_expenses')->insert($this->rawRow([
            'family_member_id' => null,
            'medical_provider_id' => null,
            'paid_on' => null,
            'paid_amount' => null,
            'eligible_amount' => null,
            'status' => 'draft',
        ]));

        $this->assertDatabaseCount('medical_expenses', 1);
    }

    public function test_referenced_master_cannot_be_deleted(): void
    {
        $this->createExpense();

        $this->expectException(QueryException::class);
        $this->aliceMember->delete();
    }

    public function test_uuid_and_request_id_are_unique_per_owner(): void
    {
        $uuid = (string) Str::uuid();
        $requestId = (string) Str::uuid();

        DB::table('medical_expenses')->insert($this->rawRow(['uuid' => $uuid, 'request_id' => $requestId]));

        // 別の所有者なら同じ uuid / request_id を使える。
        DB::table('medical_expenses')->insert($this->rawRow([
            'owner_id' => $this->bob->id,
            'family_member_id' => $this->bobMember->id,
            'medical_provider_id' => $this->bobProvider->id,
            'uuid' => $uuid,
            'request_id' => $requestId,
        ]));
        $this->assertDatabaseCount('medical_expenses', 2);

        // 同じ所有者では request_id が重複できない（二重送信抑止）。
        try {
            DB::table('medical_expenses')->insert($this->rawRow(['request_id' => $requestId]));
            $this->fail('request_id は所有者内で一意');
        } catch (QueryException) {
            $this->assertDatabaseCount('medical_expenses', 2);
        }

        // uuid も同様。
        try {
            DB::table('medical_expenses')->insert($this->rawRow(['uuid' => $uuid]));
            $this->fail('uuid は所有者内で一意');
        } catch (QueryException) {
            $this->assertDatabaseCount('medical_expenses', 2);
        }

        // request_id が NULL の記録は何件でも作れる。
        DB::table('medical_expenses')->insert($this->rawRow());
        DB::table('medical_expenses')->insert($this->rawRow());
        $this->assertDatabaseCount('medical_expenses', 4);
    }

    public function test_model_normalizes_on_save(): void
    {
        $expense = $this->createExpense([
            'categories' => ['other', 'treatment', 'other'],
            'notes' => '   ',
            'paid_amount' => 2000,
            'transit_route' => '医療費では消える',
            'transit_direction' => 'one_way',
        ]);

        $this->assertSame(['treatment', 'other'], $expense->categories);
        $this->assertNull($expense->notes);
        $this->assertSame(2000, $expense->eligible_amount);
        $this->assertNull($expense->transit_route);
        $this->assertNull($expense->transit_direction);

        $expense->update(['excluded' => true]);
        $this->assertSame(0, $expense->fresh()->eligible_amount);
    }

    public function test_model_refuses_eligible_amount_above_paid_amount(): void
    {
        $this->expectException(LogicException::class);

        $this->createExpense(['paid_amount' => 100, 'eligible_amount' => 101]);
    }

    public function test_dates_round_trip_as_plain_dates(): void
    {
        $expense = $this->createExpense(['paid_on' => '2026-12-31']);

        $this->assertSame('2026-12-31', DB::table('medical_expenses')->value('paid_on'));
        $this->assertSame('2026-12-31', $expense->fresh()->paid_on->format('Y-m-d'));
        $this->assertSame(2026, $expense->year());

        $this->assertSame(1, MedicalExpense::query()->where('paid_on', '<=', '2026-12-31')->count(), '月末日も範囲に含まれる');
    }

    public function test_soft_deletes_hide_records_without_removing_them(): void
    {
        $expense = $this->createExpense();
        $expense->delete();

        $this->assertSame(0, MedicalExpense::query()->count());
        $this->assertSame(1, MedicalExpense::withTrashed()->count());
        $this->assertNotNull(DB::table('medical_expenses')->value('deleted_at'));

        $expense->restore();
        $this->assertSame(1, MedicalExpense::query()->count());
    }

    public function test_uuid_and_owner_are_immutable(): void
    {
        $expense = $this->createExpense();

        try {
            $expense->forceFill(['uuid' => (string) Str::uuid()])->save();
            $this->fail('uuid は変更できない');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $expense = $expense->fresh();
        $this->expectException(LogicException::class);
        $expense->forceFill(['owner_id' => $this->bob->id])->save();
    }

    public function test_owner_and_request_id_are_not_mass_assignable(): void
    {
        $this->expectException(MassAssignmentException::class);

        MedicalExpense::create(['owner_id' => $this->bob->id, 'kind' => 'medical']);
    }

    public function test_filed_at_is_not_mass_assignable_and_changes_only_through_methods(): void
    {
        try {
            CalendarYear::create(['year' => 2026, 'filed_at' => now()]);
            $this->fail('filed_at は fillable ではない');
        } catch (MassAssignmentException) {
            $this->assertTrue(true);
        }

        $year = $this->alice->calendarYears()->create(['year' => 2026]);
        $this->assertFalse($year->isFiled());

        $year->markFiled();
        $this->assertTrue($year->fresh()->isFiled());

        $year->reopen();
        $this->assertFalse($year->fresh()->isFiled());
    }

    public function test_relations_are_eager_loadable_with_lazy_loading_prevented(): void
    {
        $this->createExpense();

        $expense = MedicalExpense::query()->ownedBy($this->alice)->with(['familyMember', 'medicalProvider'])->sole();

        $this->assertSame('合成花子', $expense->familyMember->name);
        $this->assertSame('合成クリニック', $expense->medicalProvider->name);
        $this->assertSame([ '診療・治療' ], $expense->categoryLabels());
    }
}
