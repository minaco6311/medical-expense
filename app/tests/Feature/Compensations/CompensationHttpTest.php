<?php

namespace Tests\Feature\Compensations;

use App\Models\CompensationAllocation;

/**
 * 検討・修正・配賦入力の画面と所有者の分離（合成データのみ）。
 */
class CompensationHttpTest extends CompensationTestCase
{
    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('compensations.index'))->assertRedirect(route('login'));
    }

    public function test_review_page_shows_actual_allocation_applied_excess_and_unallocated(): void
    {
        $target = $this->createExpense(['paid_amount' => 3000]);
        $other = $this->createExpense(['paid_amount' => 4000]);
        $compensation = $this->makeCompensation(['amount' => 6000]);
        $this->recorder()->allocate($this->alice, $compensation, $this->rows([$target->id => 5000, $other->id => 0]));

        $this->actingAs($this->alice)->get(route('compensations.index', ['year' => 2026]))
            ->assertOk()
            ->assertSee('補填の検討（2026年）')
            ->assertSee('実補填')
            ->assertSee('Excel 用補填')
            ->assertSee('適用額')
            ->assertSee('超過')
            ->assertSee('未配賦')
            ->assertSee('一部のみ配賦')
            ->assertSee('出力をブロックしています')
            ->assertSee('5,000円')
            ->assertSee('4,000円');
    }

    public function test_create_form_registers_a_compensation_without_allocating(): void
    {
        $this->actingAs($this->alice)->get(route('compensations.create', ['year' => 2026]))
            ->assertOk()->assertSee('実額')->assertSee('見込額');

        $response = $this->actingAs($this->alice)->post(route('compensations.store'), [
            'target_year' => '2026', 'kind' => 'estimated', 'amount' => '8000', 'notes' => '合成の給付',
        ]);
        $compensation = $this->alice->compensations()->sole();
        $response->assertRedirect(route('compensations.allocations.edit', $compensation));
        $this->assertSame('estimated', $compensation->kind->value);
        $this->assertSame(0, $this->allocationCount());

        $this->actingAs($this->alice)->post(route('compensations.store'), ['target_year' => '2026', 'kind' => 'x', 'amount' => '-1'])
            ->assertSessionHasErrors(['kind', 'amount']);
    }

    public function test_allocation_form_and_save(): void
    {
        $a = $this->createExpense(['paid_amount' => 3000]);
        $zero = $this->createExpense(['excluded' => true]);
        $compensation = $this->makeCompensation(['amount' => 5000]);

        $this->actingAs($this->alice)->get(route('compensations.allocations.edit', $compensation))
            ->assertOk()
            ->assertSee('配賦の入力')
            ->assertSee('name="allocations['.$a->id.']"', false)
            ->assertDontSee('name="allocations['.$zero->id.']"', false)
            ->assertSee('配賦できません')
            ->assertSee('適用額')
            ->assertSee('超過');

        $this->actingAs($this->alice)->put(route('compensations.allocations.update', $compensation), ['allocation_complete' => '1', 'allocations' => [$a->id => '5000']])
            ->assertRedirect(route('compensations.index', ['year' => 2026]));
        $this->assertSame(5000, CompensationAllocation::query()->sole()->amount);

        $this->actingAs($this->alice)->put(route('compensations.allocations.update', $compensation), ['allocation_complete' => '1', 'allocations' => [$a->id => '5001']])
            ->assertSessionHasErrors('allocations');
        $this->actingAs($this->alice)->put(route('compensations.allocations.update', $compensation), ['allocation_complete' => '1', 'allocations' => [$a->id => 'abc']])
            ->assertSessionHasErrors('allocations');
        $this->assertSame(5000, CompensationAllocation::query()->sole()->amount);
    }

    public function test_filed_year_asks_for_confirmation_over_http(): void
    {
        $this->registerYear(2026, filed: true);

        $this->actingAs($this->alice)->post(route('compensations.store'), ['target_year' => '2026', 'kind' => 'actual', 'amount' => '100'])
            ->assertSessionHas('confirmations.filed_year');
        $this->assertSame(0, $this->alice->compensations()->count());

        $this->actingAs($this->alice)->post(route('compensations.store'), ['target_year' => '2026', 'kind' => 'actual', 'amount' => '100', 'confirm' => ['filed_year' => '1']])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $this->alice->compensations()->count());
    }

    public function test_incomplete_or_malformed_submission_preserves_existing_allocations(): void
    {
        $expense = $this->createExpense();
        $grant = $this->makeCompensation();
        $this->recorder()->allocate($this->alice, $grant, $this->rows([$expense->id => 5000]));
        $url = route('compensations.allocations.update', $grant);

        $this->actingAs($this->alice)->put($url, ['allocations' => []])
            ->assertSessionHasErrors('allocation_complete');
        $this->put($url, ['allocation_complete' => '1', 'allocations_json' => 'incomplete'])
            ->assertSessionHasErrors('allocations');
        $this->assertSame(5000, CompensationAllocation::query()->sole()->amount);

        $this->put($url, ['allocation_complete' => '1', 'allocations_json' => '{}'])
            ->assertRedirect(route('compensations.index', ['year' => 2026]));
        $this->assertSame(0, $this->allocationCount());
    }

    public function test_other_owners_compensations_are_404(): void
    {
        $bobCompensation = $this->makeCompensation([], $this->bob);
        $bobExpense = $this->createExpense([], $this->bob);

        $this->actingAs($this->alice)->get(route('compensations.edit', $bobCompensation))->assertNotFound();
        $this->actingAs($this->alice)->get(route('compensations.allocations.edit', $bobCompensation))->assertNotFound();
        $this->actingAs($this->alice)->put(route('compensations.update', $bobCompensation), ['target_year' => '2026', 'kind' => 'actual', 'amount' => '1'])->assertNotFound();
        $this->actingAs($this->alice)->put(route('compensations.allocations.update', $bobCompensation), ['allocation_complete' => '1', 'allocations' => [$bobExpense->id => '1']])->assertNotFound();
        $this->actingAs($this->alice)->delete(route('compensations.destroy', $bobCompensation))->assertNotFound();
        $this->assertSame(1, $this->bob->compensations()->count());

        // 自分の給付に他人の記録 ID を送っても配賦されない。
        $mine = $this->makeCompensation();
        $this->actingAs($this->alice)->put(route('compensations.allocations.update', $mine), ['allocation_complete' => '1', 'allocations' => [$bobExpense->id => '100']])
            ->assertSessionHasErrors('allocations');
        $this->assertSame(0, $this->allocationCount());
    }
}
