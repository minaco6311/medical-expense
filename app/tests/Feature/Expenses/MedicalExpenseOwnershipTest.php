<?php

namespace Tests\Feature\Expenses;

use App\Models\MedicalExpense;
use App\Services\Expenses\ExpenseRecorder;
use App\Services\Expenses\ExpenseSearch;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

class MedicalExpenseOwnershipTest extends ExpenseTestCase
{
    public function test_other_owner_cannot_open_or_change_a_record(): void
    {
        $expense = $this->createExpense(['notes' => '甲の記録']);
        $bobPayload = $this->medicalPayload([
            'family_member_id' => (string) $this->bobMember->id,
            'medical_provider_id' => (string) $this->bobProvider->id,
            'notes' => '乙による書き換え',
        ]);

        $this->actingAs($this->bob)->get(route('expenses.edit', $expense))->assertNotFound();
        $this->actingAs($this->bob)->put(route('expenses.update', $expense), $bobPayload)->assertNotFound();
        $this->actingAs($this->bob)->delete(route('expenses.destroy', $expense))->assertNotFound();

        $fresh = $expense->fresh();
        $this->assertSame('甲の記録', $fresh->notes);
        $this->assertNull($fresh->deleted_at);
        $this->assertSame($this->alice->id, $fresh->owner_id);
    }

    public function test_other_owner_cannot_restore_or_force_delete(): void
    {
        $expense = $this->createExpense();
        $expense->delete();

        $this->actingAs($this->bob)->post(route('expenses.restore', $expense))->assertNotFound();
        $this->actingAs($this->bob)
            ->delete(route('expenses.force-destroy', $expense), ['confirm' => ['force_delete' => '1']])
            ->assertNotFound();

        $this->assertSoftDeleted($expense);
        $this->assertDatabaseHas('medical_expenses', ['id' => $expense->id]);

        $this->actingAs($this->bob)->get(route('expenses.trash'))
            ->assertOk()
            ->assertDontSee('合成クリニック')
            ->assertSee('ゴミ箱は空です。');
    }

    public function test_missing_id_is_indistinguishable_from_other_owners_id(): void
    {
        $expense = $this->createExpense();

        $this->actingAs($this->bob)->get(route('expenses.edit', $expense))->assertNotFound();
        $this->actingAs($this->bob)->get(route('expenses.edit', 999999))->assertNotFound();
    }

    public function test_store_rejects_other_owners_family_and_provider(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['family_member_id' => (string) $this->bobMember->id]))
            ->assertSessionHasErrors('family_member_id');

        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['medical_provider_id' => (string) $this->bobProvider->id]))
            ->assertSessionHasErrors('medical_provider_id');

        // 下書きでも他の所有者の ID は入れられない。
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), ['kind' => 'medical', 'status' => 'draft', 'family_member_id' => (string) $this->bobMember->id])
            ->assertSessionHasErrors('family_member_id');

        // 存在しない ID・数字以外も同様。
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['family_member_id' => '999999']))
            ->assertSessionHasErrors('family_member_id');
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['family_member_id' => '1 or 1=1']))
            ->assertSessionHasErrors('family_member_id');

        $this->assertDatabaseCount('medical_expenses', 0);
    }

    public function test_update_rejects_moving_a_record_to_other_owners_master(): void
    {
        $expense = $this->createExpense();

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['family_member_id' => (string) $this->bobMember->id]))
            ->assertSessionHasErrors('family_member_id');

        $this->assertSame($this->aliceMember->id, $expense->fresh()->family_member_id);
    }

    public function test_other_owners_archived_id_is_not_allowed_as_existing_reference(): void
    {
        // 乙のアーカイブ済みマスタを、甲の記録が「既存の参照」として許可されることはない。
        $this->bobProvider->archive();
        $expense = $this->createExpense();

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['medical_provider_id' => (string) $this->bobProvider->id]))
            ->assertSessionHasErrors('medical_provider_id');
    }

    public function test_index_and_totals_never_include_other_owners_records(): void
    {
        $own = $this->createExpense(['paid_amount' => 1000]);
        $this->createExpense(['paid_amount' => 7777777], $this->bob);

        $response = $this->actingAs($this->alice)->get(route('expenses.index'))->assertOk();
        $this->assertSame([$own->id], $response->viewData('expenses')->getCollection()->pluck('id')->all());
        $this->assertSame(['count' => 1, 'paid' => 1000, 'eligible' => 1000], $response->viewData('totals'));
        $response->assertDontSee('7,777,777');

        $bobResponse = $this->actingAs($this->bob)->get(route('expenses.index'))->assertOk();
        $this->assertSame(['count' => 1, 'paid' => 7777777, 'eligible' => 7777777], $bobResponse->viewData('totals'));
    }

    public function test_search_filter_with_other_owners_ids_is_rejected_and_returns_nothing(): void
    {
        $this->createExpense();
        $this->createExpense([], $this->bob);

        foreach (['family_member_id' => $this->bobMember->id, 'medical_provider_id' => $this->bobProvider->id] as $key => $id) {
            $response = $this->actingAs($this->alice)->get(route('expenses.index', [$key => $id]))->assertOk();

            $this->assertTrue($response->viewData('search')->hasErrors(), $key);
            $this->assertSame(0, $response->viewData('expenses')->total(), $key);
            $this->assertSame(['count' => 0, 'paid' => 0, 'eligible' => 0], $response->viewData('totals'), $key);
        }
    }

    public function test_free_word_search_does_not_match_other_owners_master_names(): void
    {
        $this->createExpense(['notes' => '甲']);
        $this->createExpense(['notes' => '乙'], $this->bob);

        // 乙の家族名「合成太郎」で甲の画面を検索しても、乙の記録は出ない。
        $response = $this->actingAs($this->alice)->get(route('expenses.index', ['q' => '合成太郎']))->assertOk();
        $this->assertSame(0, $response->viewData('expenses')->total());

        $response = $this->actingAs($this->alice)->get(route('expenses.index', ['q' => '合成花子']))->assertOk();
        $this->assertSame(1, $response->viewData('expenses')->total());
    }

    public function test_recorder_does_not_touch_other_owners_record(): void
    {
        $expense = $this->createExpense();
        $recorder = new ExpenseRecorder;

        try {
            $recorder->trash($this->bob, $expense);
            $this->fail('他の所有者の記録は削除できない');
        } catch (ModelNotFoundException) {
            $this->assertNull($expense->fresh()->deleted_at);
        }

        $this->expectException(ModelNotFoundException::class);
        $recorder->update($this->bob, $expense, ['notes' => '乙']);
    }

    public function test_search_object_is_scoped_to_its_owner(): void
    {
        $this->createExpense();
        $this->createExpense([], $this->bob);

        $request = Request::create('/expenses', 'GET');
        $request->setUserResolver(fn () => $this->bob);

        $this->assertSame(1, ExpenseSearch::fromRequest($request)->query()->count());
        $this->assertSame($this->bob->id, ExpenseSearch::fromRequest($request)->query()->sole()->owner_id);
        $this->assertSame(2, MedicalExpense::query()->count(), '他の所有者の記録は存在している（絞り込みで見えないだけ）');
    }
}
