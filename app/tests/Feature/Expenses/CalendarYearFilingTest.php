<?php

namespace Tests\Feature\Expenses;

use App\Models\MedicalExpense;
use Illuminate\Support\Str;

/**
 * 年度の申告済み設定と、申告済み年度の記録を触るときの確認（既存の年・移動先の年の両方）。
 */
class CalendarYearFilingTest extends ExpenseTestCase
{
    public function test_years_page_registers_and_lists_years(): void
    {
        $this->actingAs($this->alice)->get(route('years.index'))
            ->assertOk()
            ->assertSee('年度')
            ->assertSee('登録されている年度はありません。');

        $this->actingAs($this->alice)->post(route('years.store'), ['year' => '2026'])
            ->assertRedirect(route('years.index'))
            ->assertSessionHas('status', '2026年を登録しました。');
        $this->actingAs($this->alice)->post(route('years.store'), ['year' => '2026'])
            ->assertSessionHas('status', '2026年は既に登録されています。');
        $this->assertSame(1, $this->alice->calendarYears()->count());

        $this->actingAs($this->alice)->post(route('years.store'), ['year' => '999'])->assertSessionHasErrors('year');
        $this->actingAs($this->alice)->post(route('years.store'), ['year' => 'abc'])->assertSessionHasErrors('year');

        $this->createExpense(['paid_on' => '2026-06-01']);
        $this->actingAs($this->alice)->get(route('years.index'))
            ->assertOk()
            ->assertSee('2026年')
            ->assertSee('未申告')
            ->assertSee('申告済みにする');
    }

    public function test_file_and_reopen_a_year(): void
    {
        $this->registerYear(2026);

        $this->actingAs($this->alice)->post(route('years.file', 2026))
            ->assertRedirect(route('years.index'))
            ->assertSessionHas('status', '2026年を申告済みにしました。');
        $this->assertNotNull($this->alice->calendarYears()->where('year', 2026)->sole()->filed_at);

        $this->actingAs($this->alice)->get(route('years.index'))->assertSee('申告済み（')->assertSee('申告済みを解除');

        // 解除には確認が必要。
        $this->actingAs($this->alice)->post(route('years.reopen', 2026))->assertSessionHas('confirmations.reopen');
        $this->assertNotNull($this->alice->calendarYears()->where('year', 2026)->sole()->filed_at);

        $this->actingAs($this->alice)->post(route('years.reopen', 2026), ['confirm' => ['reopen' => '1']])
            ->assertRedirect(route('years.index'));
        $this->assertNull($this->alice->calendarYears()->where('year', 2026)->sole()->filed_at);
    }

    public function test_filing_a_year_with_drafts_needs_confirmation(): void
    {
        $this->registerYear(2026);
        $this->createExpense(['paid_on' => '2026-05-01', 'paid_amount' => null, 'categories' => null, 'status' => 'draft']);

        $this->actingAs($this->alice)->post(route('years.file', 2026))->assertSessionHas('confirmations.drafts');
        $this->assertNull($this->alice->calendarYears()->where('year', 2026)->sole()->filed_at);

        $this->actingAs($this->alice)->post(route('years.file', 2026), ['confirm' => ['drafts' => '1']])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($this->alice->calendarYears()->where('year', 2026)->sole()->filed_at);
    }

    public function test_other_owner_cannot_file_or_reopen_my_year(): void
    {
        $this->registerYear(2026);

        $this->actingAs($this->bob)->post(route('years.file', 2026))->assertNotFound();
        $this->actingAs($this->bob)->post(route('years.reopen', 2026), ['confirm' => ['reopen' => '1']])->assertNotFound();
        $this->assertNull($this->alice->calendarYears()->where('year', 2026)->sole()->filed_at);

        // 乙の画面に甲の年度は出ない。
        $this->actingAs($this->bob)->get(route('years.index'))->assertOk()->assertSee('登録されている年度はありません。');
    }

    public function test_year_status_is_per_owner(): void
    {
        $this->registerYear(2026, filed: true);
        $bobExpense = $this->createExpense([], $this->bob);

        // 乙の2026年は未申告なので、確認なしで変更できる。
        $this->actingAs($this->bob)
            ->put(route('expenses.update', $bobExpense), $this->medicalPayload([
                'family_member_id' => (string) $this->bobMember->id,
                'medical_provider_id' => (string) $this->bobProvider->id,
                'notes' => '乙の変更',
            ]))
            ->assertSessionMissing('confirmations');
        $this->assertSame('乙の変更', $bobExpense->fresh()->notes);
    }

    public function test_editing_a_record_in_a_filed_year_needs_confirmation(): void
    {
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense(['paid_on' => '2026-03-05']);

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['notes' => '申告後の変更']))
            ->assertSessionHas('confirmations.filed_year');
        $this->assertNull($expense->fresh()->notes, '確認が無ければ変更されない');

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['notes' => '申告後の変更', 'confirm' => ['filed_year' => '1']]))
            ->assertSessionHasNoErrors();
        $this->assertSame('申告後の変更', $expense->fresh()->notes);
    }

    public function test_confirmation_message_names_the_filed_year(): void
    {
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense(['paid_on' => '2026-03-05']);

        $this->actingAs($this->alice)
            ->from(route('expenses.edit', $expense))
            ->put(route('expenses.update', $expense), $this->medicalPayload())
            ->assertRedirect(route('expenses.edit', $expense));

        $this->actingAs($this->alice)->get(route('expenses.edit', $expense))
            ->assertOk()
            ->assertSee('申告済みの年度（2026年）の記録を変更します。')
            ->assertSee('name="confirm[filed_year]"', false);
    }

    public function test_moving_into_a_filed_year_needs_confirmation(): void
    {
        $this->registerYear(2025);
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense(['paid_on' => '2025-12-31']);

        // 2025（未申告）→ 2026（申告済み）への移動は、移動先の年度で確認が必要。
        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['paid_on' => '2026-01-01']))
            ->assertSessionHas('confirmations.filed_year');
        $this->assertSame('2025-12-31', $expense->fresh()->paid_on->format('Y-m-d'));

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['paid_on' => '2026-01-01', 'confirm' => ['filed_year' => '1']]))
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-01-01', $expense->fresh()->paid_on->format('Y-m-d'));
    }

    public function test_moving_out_of_a_filed_year_needs_confirmation(): void
    {
        $this->registerYear(2025);
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense(['paid_on' => '2026-01-01']);

        // 2026（申告済み）→ 2025（未申告）への移動は、元の年度で確認が必要。
        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['paid_on' => '2025-12-31']))
            ->assertSessionHas('confirmations.filed_year');
        $this->assertSame('2026-01-01', $expense->fresh()->paid_on->format('Y-m-d'));

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['paid_on' => '2025-12-31', 'confirm' => ['filed_year' => '1']]))
            ->assertSessionHasNoErrors();
        $this->assertSame('2025-12-31', $expense->fresh()->paid_on->format('Y-m-d'));
    }

    public function test_moving_between_unfiled_years_needs_no_confirmation(): void
    {
        $this->registerYear(2025);
        $this->registerYear(2026);
        $this->registerYear(2027, filed: true);
        $expense = $this->createExpense(['paid_on' => '2025-12-31']);

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['paid_on' => '2026-01-01']))
            ->assertSessionMissing('confirmations')
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-01-01', $expense->fresh()->paid_on->format('Y-m-d'));
    }

    public function test_unregistered_year_is_treated_as_not_filed(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['paid_on' => '2031-01-01']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('expenses.index'));
        $this->assertDatabaseCount('medical_expenses', 1);
    }

    public function test_creating_in_a_filed_year_needs_confirmation(): void
    {
        $this->registerYear(2026, filed: true);

        $this->actingAs($this->alice)->post(route('expenses.store'), $this->medicalPayload())
            ->assertSessionHas('confirmations.filed_year');
        $this->assertDatabaseCount('medical_expenses', 0);

        $this->actingAs($this->alice)->post(route('expenses.store'), $this->medicalPayload(['confirm' => ['filed_year' => '1']]))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('medical_expenses', 1);

        // 下書き（通院日なし）は年度が決まらないので確認不要。
        $this->actingAs($this->alice)->post(route('expenses.store'), ['kind' => 'medical', 'status' => 'draft'])
            ->assertSessionMissing('confirmations');
        $this->assertDatabaseCount('medical_expenses', 2);
    }

    public function test_both_confirmations_can_be_required_together(): void
    {
        $this->registerYear(2026, filed: true);

        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => '0']))
            ->assertSessionHas('confirmations.amount')
            ->assertSessionHas('confirmations.filed_year');

        // 片方だけでは足りない。
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => '0', 'confirm' => ['amount' => '1']]))
            ->assertSessionHas('confirmations.filed_year');
        $this->assertDatabaseCount('medical_expenses', 0);

        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => '0', 'confirm' => ['amount' => '1', 'filed_year' => '1']]))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('medical_expenses', 1);
    }

    public function test_trash_and_restore_in_a_filed_year_need_confirmation(): void
    {
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense(['paid_on' => '2026-03-05']);

        $this->actingAs($this->alice)->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('申告済みの2026年の記録であることを確認しました');

        // 削除
        $this->actingAs($this->alice)->delete(route('expenses.destroy', $expense))
            ->assertSessionHas('confirmations.filed_year');
        $this->assertNotSoftDeleted($expense);

        $this->actingAs($this->alice)->delete(route('expenses.destroy', $expense), ['confirm' => ['filed_year' => '1']])
            ->assertRedirect(route('expenses.index'));
        $this->assertSoftDeleted($expense);

        // 復元
        $this->actingAs($this->alice)->post(route('expenses.restore', $expense))
            ->assertSessionHas('confirmations.filed_year');
        $this->assertSoftDeleted($expense);

        $this->actingAs($this->alice)->post(route('expenses.restore', $expense), ['confirm' => ['filed_year' => '1']])
            ->assertRedirect(route('expenses.edit', $expense));
        $this->assertNotSoftDeleted($expense);
    }

    public function test_force_delete_in_a_filed_year_needs_both_confirmations(): void
    {
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense(['paid_on' => '2026-03-05']);
        $expense->delete();

        $this->actingAs($this->alice)->get(route('expenses.trash'))
            ->assertOk()
            ->assertSee('name="confirm[force_delete]"', false)
            ->assertSee('name="confirm[filed_year]"', false);

        $this->actingAs($this->alice)->delete(route('expenses.force-destroy', $expense), ['confirm' => ['force_delete' => '1']])
            ->assertSessionHas('confirmations.filed_year');
        $this->assertDatabaseHas('medical_expenses', ['id' => $expense->id]);

        $this->actingAs($this->alice)->delete(route('expenses.force-destroy', $expense), ['confirm' => ['filed_year' => '1']])
            ->assertSessionHas('confirmations.force_delete');
        $this->assertDatabaseHas('medical_expenses', ['id' => $expense->id]);

        $this->actingAs($this->alice)->delete(route('expenses.force-destroy', $expense), ['confirm' => ['force_delete' => '1', 'filed_year' => '1']])
            ->assertRedirect(route('expenses.trash'));
        $this->assertDatabaseMissing('medical_expenses', ['id' => $expense->id]);
    }

    public function test_trash_and_restore_in_an_unfiled_year_need_no_year_confirmation(): void
    {
        $this->registerYear(2026);
        $expense = $this->createExpense(['paid_on' => '2026-03-05']);

        $this->actingAs($this->alice)->delete(route('expenses.destroy', $expense))->assertSessionMissing('confirmations');
        $this->assertSoftDeleted($expense);
        $this->actingAs($this->alice)->post(route('expenses.restore', $expense))->assertSessionMissing('confirmations');
        $this->assertNotSoftDeleted($expense);
    }

    public function test_reopening_a_year_removes_the_confirmation_requirement(): void
    {
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense(['paid_on' => '2026-03-05']);

        $this->actingAs($this->alice)->post(route('years.reopen', 2026), ['confirm' => ['reopen' => '1']]);

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['notes' => '解除後の変更']))
            ->assertSessionMissing('confirmations');
        $this->assertSame('解除後の変更', $expense->fresh()->notes);
    }

    public function test_year_confirmation_is_decided_inside_the_locked_transaction(): void
    {
        $this->registerYear(2026);
        $expense = $this->createExpense(['paid_on' => '2026-03-05']);

        // フォームを開いた後に別の操作で申告済みになった場合も、保存時の状態で判定される。
        $this->alice->calendarYears()->where('year', 2026)->sole()->markFiled();

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['notes' => '遅れて保存']))
            ->assertSessionHas('confirmations.filed_year');

        $this->assertSame(1, MedicalExpense::query()->count());
        $this->assertNotSame('遅れて保存', $expense->fresh()->notes);
        $this->assertTrue(Str::isUuid($expense->fresh()->uuid));
    }
}
