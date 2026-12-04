<?php

namespace Tests\Feature\Expenses;

use App\Models\MedicalExpense;

class TransitExpenseTest extends ExpenseTestCase
{
    public function test_transit_create_form_prefills_other_category(): void
    {
        $this->actingAs($this->alice)->get(route('expenses.create', ['kind' => 'transit']))
            ->assertOk()
            ->assertSee('交通費の追加')
            ->assertSee('区間')
            ->assertSee('片道')
            ->assertSee('往復')
            ->assertSee('value="other" checked', false)
            ->assertDontSee('value="treatment" checked', false);

        $this->actingAs($this->alice)->get(route('expenses.create'))
            ->assertOk()
            ->assertSee('医療費の追加')
            ->assertDontSee('value="other" checked', false);
    }

    public function test_transit_record_is_created_with_route_and_direction(): void
    {
        $transitProvider = $this->alice->medicalProviders()->create(['name' => '合成電鉄', 'type' => 'transit']);

        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->transitPayload(['medical_provider_id' => (string) $transitProvider->id]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHas('status', '交通費を登録しました。');

        $expense = MedicalExpense::query()->sole();
        $this->assertTrue($expense->isTransit());
        $this->assertSame($transitProvider->id, $expense->medical_provider_id);
        $this->assertSame('合成駅〜合成病院前', $expense->transit_route);
        $this->assertSame('round_trip', $expense->transit_direction->value);
        $this->assertSame('往復', $expense->transit_direction->label());
        $this->assertSame(['other'], $expense->categories);
        $this->assertSame(640, $expense->eligible_amount);
        $this->assertSame('合成の通院', $expense->notes);
    }

    public function test_confirmed_transit_requires_route_direction_and_category(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->transitPayload([
                'transit_route' => '',
                'transit_direction' => '',
                'categories' => [],
            ]))
            ->assertSessionHasErrors(['transit_route', 'transit_direction', 'categories']);

        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->transitPayload(['transit_direction' => 'sideways']))
            ->assertSessionHasErrors('transit_direction');

        $this->assertDatabaseCount('medical_expenses', 0);
    }

    public function test_transit_draft_allows_missing_route(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), ['kind' => 'transit', 'status' => 'draft', 'paid_amount' => '300'])
            ->assertSessionHasNoErrors();

        $expense = MedicalExpense::query()->sole();
        $this->assertTrue($expense->isTransit());
        $this->assertTrue($expense->isDraft());
        $this->assertNull($expense->transit_route);
        $this->assertSame(300, $expense->eligible_amount);
    }

    public function test_medical_kind_discards_transit_fields(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload([
                'transit_route' => '無視される区間',
                'transit_direction' => 'one_way',
            ]))
            ->assertSessionHasNoErrors();

        $expense = MedicalExpense::query()->sole();
        $this->assertNull($expense->transit_route);
        $this->assertNull($expense->transit_direction);
    }

    public function test_transit_excluded_has_zero_eligible_amount(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->transitPayload(['excluded' => '1', 'categories' => []]))
            ->assertSessionHasNoErrors();

        $expense = MedicalExpense::query()->sole();
        $this->assertSame(0, $expense->eligible_amount);
        $this->assertSame(640, $expense->paid_amount);
    }

    public function test_transit_amount_boundaries_use_the_same_confirmations(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->transitPayload(['paid_amount' => '0']))
            ->assertSessionHas('confirmations.amount');
        $this->assertDatabaseCount('medical_expenses', 0);
    }

    public function test_transit_is_listed_with_route_and_direction(): void
    {
        $this->createExpense([
            'kind' => 'transit',
            'transit_route' => '合成駅〜合成病院前',
            'transit_direction' => 'one_way',
            'categories' => ['other'],
            'paid_amount' => 320,
        ]);

        $this->actingAs($this->alice)->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('交通費')
            ->assertSee('合成駅〜合成病院前')
            ->assertSee('片道');
    }

    public function test_transit_can_be_edited(): void
    {
        $expense = $this->createExpense([
            'kind' => 'transit', 'transit_route' => '旧区間', 'transit_direction' => 'one_way',
            'categories' => ['other'], 'paid_amount' => 320,
        ]);

        $this->actingAs($this->alice)->get(route('expenses.edit', $expense))
            ->assertOk()
            ->assertSee('交通費の編集')
            ->assertSee('旧区間');

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->transitPayload(['transit_route' => '新区間', 'transit_direction' => 'round_trip', 'paid_amount' => '640']))
            ->assertSessionHasNoErrors();

        $fresh = $expense->fresh();
        $this->assertSame('新区間', $fresh->transit_route);
        $this->assertSame('round_trip', $fresh->transit_direction->value);
        $this->assertSame(640, $fresh->paid_amount);
    }
}
