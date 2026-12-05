<?php

namespace Tests\Feature\Expenses;

use App\Models\MedicalExpense;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MedicalExpenseCrudTest extends ExpenseTestCase
{
    public function test_same_day_same_amount_can_be_saved_as_a_separate_record_after_confirmation(): void
    {
        $this->createExpense();
        $payload = $this->medicalPayload();
        $this->actingAs($this->alice)->post(route('expenses.store'), $payload)
            ->assertSessionHas('confirmations.duplicate');
        $this->assertDatabaseCount('medical_expenses', 1);

        $this->post(route('expenses.store'), $payload + ['confirm' => ['duplicate' => '1']])
            ->assertRedirect(route('expenses.index'));
        $this->assertDatabaseCount('medical_expenses', 2);
    }
    public function test_detail_is_visible_only_to_the_owner(): void
    {
        $expense = $this->createExpense(['notes' => '詳細画面テストの合成メモ']);

        $this->get(route('expenses.show', $expense))->assertRedirect(route('login'));
        $this->actingAs($this->bob)->get(route('expenses.show', $expense))->assertNotFound();
        $this->actingAs($this->alice)->get(route('expenses.show', $expense))
            ->assertOk()->assertSee('詳細画面テストの合成メモ');
    }

    public function test_array_fields_return_a_usable_validation_form(): void
    {
        $this->actingAs($this->alice)
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => ['1200'], 'family_member_id' => ['bogus']]))
            ->assertRedirect(route('expenses.create'))
            ->assertSessionHasErrors(['paid_amount', 'family_member_id']);

        $this->get(route('expenses.create'))->assertOk()->assertSee('整数（円）で入力してください');
        $this->assertDatabaseCount('medical_expenses', 0);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('expenses.index'))->assertRedirect(route('login'));
        $this->get(route('expenses.create'))->assertRedirect(route('login'));
        $this->post(route('expenses.store'), $this->medicalPayload())->assertRedirect(route('login'));
        $this->get(route('expenses.trash'))->assertRedirect(route('login'));
        $this->get(route('years.index'))->assertRedirect(route('login'));
    }

    public function test_index_and_forms_are_japanese(): void
    {
        $this->actingAs($this->alice)->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('医療費・交通費の一覧')
            ->assertSee('記録はまだありません。')
            ->assertSee(route('expenses.create'), false)
            ->assertSee(route('expenses.trash'), false);

        $this->actingAs($this->alice)->get(route('expenses.create'))
            ->assertOk()
            ->assertSee('医療費の追加')
            ->assertSee('通院日')
            ->assertSee('下書きとして保存')
            ->assertSee('確定して保存')
            ->assertSee('合成クリニック')
            ->assertDontSee('合成病院');
    }

    public function test_store_creates_confirmed_record_for_logged_in_owner(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['owner_id' => $this->bob->id]))
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHas('status', '医療費を登録しました。');

        $expense = MedicalExpense::query()->sole();
        $this->assertSame($this->alice->id, $expense->owner_id);
        $this->assertSame($this->aliceMember->id, $expense->family_member_id);
        $this->assertSame($this->aliceProvider->id, $expense->medical_provider_id);
        $this->assertSame('2026-03-05', DB::table('medical_expenses')->value('paid_on'));
        $this->assertSame('2026-03-05', $expense->paid_on->format('Y-m-d'));
        $this->assertSame(5000, $expense->paid_amount);
        $this->assertSame(5000, $expense->eligible_amount, '対象額が空なら支払額と同じになる');
        $this->assertFalse($expense->excluded);
        $this->assertSame(['treatment'], $expense->categories);
        $this->assertSame('合成メモ', $expense->notes);
        $this->assertTrue($expense->status->value === 'confirmed');
        $this->assertTrue(Str::isUuid($expense->uuid));
        $this->assertNull($expense->transit_route);
    }

    public function test_draft_can_be_saved_with_nothing_but_kind(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), ['kind' => 'medical', 'status' => 'draft'])
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHas('status', '医療費を下書きとして登録しました。');

        $expense = MedicalExpense::query()->sole();
        $this->assertTrue($expense->isDraft());
        $this->assertNull($expense->family_member_id);
        $this->assertNull($expense->medical_provider_id);
        $this->assertNull($expense->paid_on);
        $this->assertNull($expense->paid_amount);
        $this->assertNull($expense->eligible_amount);
        $this->assertNull($expense->categories);
    }

    public function test_confirmed_requires_core_fields_and_category(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), ['kind' => 'medical', 'status' => 'confirmed'])
            ->assertSessionHasErrors(['family_member_id', 'medical_provider_id', 'paid_on', 'paid_amount', 'categories']);

        $this->assertDatabaseCount('medical_expenses', 0);
    }

    public function test_excluded_record_has_zero_eligible_amount_and_needs_no_category(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload([
                'excluded' => '1',
                'eligible_amount' => '3000',
                'categories' => [],
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('expenses.index'));

        $expense = MedicalExpense::query()->sole();
        $this->assertTrue($expense->excluded);
        $this->assertSame(0, $expense->eligible_amount);
        $this->assertSame(5000, $expense->paid_amount);
    }

    public function test_eligible_amount_must_not_exceed_paid_amount(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => '1000', 'eligible_amount' => '1001']))
            ->assertSessionHasErrors(['eligible_amount' => '対象額は支払額以下にしてください。']);
        $this->assertDatabaseCount('medical_expenses', 0);

        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => '1000', 'eligible_amount' => '1000']))
            ->assertSessionHasNoErrors();
        $this->assertSame(1000, MedicalExpense::query()->sole()->eligible_amount);
    }

    public function test_partial_eligible_amount_is_kept(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => '1,000円', 'eligible_amount' => '３００']))
            ->assertSessionHasNoErrors();

        $expense = MedicalExpense::query()->sole();
        $this->assertSame(1000, $expense->paid_amount);
        $this->assertSame(300, $expense->eligible_amount);
    }

    public function test_categories_reject_duplicates_and_unknown_values(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['categories' => ['treatment', 'treatment']]))
            ->assertSessionHasErrors('categories.1');

        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['categories' => ['unknown']]))
            ->assertSessionHasErrors('categories.0');

        $this->assertDatabaseCount('medical_expenses', 0);
    }

    public function test_categories_are_stored_in_definition_order(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['categories' => ['other', 'treatment', 'care']]))
            ->assertSessionHasNoErrors();

        $this->assertSame(['treatment', 'care', 'other'], MedicalExpense::query()->sole()->categories);
    }

    public function test_amount_boundaries_require_confirmation(): void
    {
        $post = fn (string $amount, array $extra = []) => $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => $amount, 'request_id' => (string) Str::uuid()] + $extra));

        // 0円: 確認が無ければ保存しない。
        $post('0')->assertSessionHas('confirmations.amount')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('medical_expenses', 0);

        // 確認すれば保存できる。
        $post('0', ['confirm' => ['amount' => '1']])->assertSessionHasNoErrors()->assertRedirect(route('expenses.index'));
        $this->assertDatabaseCount('medical_expenses', 1);

        // 1円・9,999,999円は確認不要。
        $post('1')->assertSessionMissing('confirmations');
        $post('9999999')->assertSessionMissing('confirmations');
        $this->assertDatabaseCount('medical_expenses', 3);

        // 10,000,000円（1,000万円）以上は確認が必要。
        $post('10000000')->assertSessionHas('confirmations.amount');
        $this->assertDatabaseCount('medical_expenses', 3);
        $post('10000000', ['confirm' => ['amount' => '1']])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('medical_expenses', 4);

        // 上限（999,999,999円）は通り、超えると入力エラー。
        $post('999999999', ['confirm' => ['amount' => '1']])->assertSessionHasNoErrors();
        $post('1000000000', ['confirm' => ['amount' => '1']])->assertSessionHasErrors('paid_amount');
        $this->assertDatabaseCount('medical_expenses', 5);

        // 負数・小数・文字は入力エラー。
        $post('-1')->assertSessionHasErrors('paid_amount');
        $post('12.5')->assertSessionHasErrors('paid_amount');
        $post('abc')->assertSessionHasErrors('paid_amount');
        $this->assertDatabaseCount('medical_expenses', 5);
    }

    public function test_confirmation_checkbox_is_rendered_after_redirect_back(): void
    {
        $this->actingAs($this->alice)
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => '0']))
            ->assertRedirect(route('expenses.create'));

        $this->actingAs($this->alice)->get(route('expenses.create'))
            ->assertOk()
            ->assertSee('name="confirm[amount]"', false)
            ->assertSee('支払額が0円です');
    }

    public function test_date_validation(): void
    {
        foreach (['2026-02-30', '0999-12-31', '2026/03/05', 'abc'] as $date) {
            $this->actingAs($this->alice)
                ->post(route('expenses.store'), $this->medicalPayload(['paid_on' => $date]))
                ->assertSessionHasErrors('paid_on');
        }
        $this->assertDatabaseCount('medical_expenses', 0);
    }

    public function test_notes_length_limit(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['notes' => str_repeat('あ', 1000)]))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['notes' => str_repeat('あ', 1001)]))
            ->assertSessionHasErrors('notes');
        $this->assertDatabaseCount('medical_expenses', 1);
    }

    public function test_duplicate_submission_with_same_request_id_creates_one_record(): void
    {
        $payload = $this->medicalPayload();

        $this->actingAs($this->alice)->post(route('expenses.store'), $payload)->assertRedirect(route('expenses.index'));
        $second = $this->actingAs($this->alice)->post(route('expenses.store'), $payload);

        $expense = MedicalExpense::query()->sole();
        $second->assertRedirect(route('expenses.edit', $expense))
            ->assertSessionHas('status', 'この内容は既に登録されています（二重送信を防ぎました）。');
        $this->assertSame(strtolower($payload['request_id']), $expense->request_id);
    }

    public function test_request_id_must_be_a_uuid_and_is_scoped_per_owner(): void
    {
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload(['request_id' => 'not-a-uuid']))
            ->assertSessionHasErrors('request_id');
        $this->assertDatabaseCount('medical_expenses', 0);

        // 同じ request_id でも別の所有者なら別の記録として作れる。
        $requestId = (string) Str::uuid();
        $this->actingAs($this->alice)->post(route('expenses.store'), $this->medicalPayload(['request_id' => $requestId]));
        $this->actingAs($this->bob)->post(route('expenses.store'), $this->medicalPayload([
            'request_id' => $requestId,
            'family_member_id' => (string) $this->bobMember->id,
            'medical_provider_id' => (string) $this->bobProvider->id,
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('medical_expenses', 2);
    }

    public function test_edit_form_shows_existing_values_and_update_saves(): void
    {
        $expense = $this->createExpense(['paid_amount' => 5000, 'notes' => '合成の元メモ']);

        $this->actingAs($this->alice)->get(route('expenses.edit', $expense))
            ->assertOk()
            ->assertSee('医療費の編集')
            ->assertSee('value="2026-03-05"', false)
            ->assertSee('合成の元メモ');

        $other = $this->alice->medicalProviders()->create(['name' => '合成薬局', 'type' => 'pharmacy']);

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload([
                'medical_provider_id' => (string) $other->id,
                'paid_amount' => '8000',
                'categories' => ['medicine', 'treatment'],
                'notes' => '更新後',
            ]))
            ->assertRedirect(route('expenses.edit', $expense))
            ->assertSessionHas('status', '医療費を更新しました。');

        $fresh = $expense->fresh();
        $this->assertSame($other->id, $fresh->medical_provider_id);
        $this->assertSame(8000, $fresh->paid_amount);
        $this->assertSame(8000, $fresh->eligible_amount);
        $this->assertSame(['treatment', 'medicine'], $fresh->categories);
        $this->assertSame('更新後', $fresh->notes);
        $this->assertSame($expense->uuid, $fresh->uuid);
        $this->assertSame($this->alice->id, $fresh->owner_id);
    }

    public function test_update_can_turn_a_draft_into_confirmed(): void
    {
        $draft = $this->createExpense([
            'family_member_id' => null, 'medical_provider_id' => null, 'paid_on' => null,
            'paid_amount' => null, 'categories' => null, 'status' => 'draft',
        ]);

        $this->actingAs($this->alice)->get(route('expenses.edit', $draft))
            ->assertOk()
            ->assertSee('下書きとして保存');

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $draft), $this->medicalPayload())
            ->assertSessionHasNoErrors();

        $this->assertSame('confirmed', $draft->fresh()->status->value);
        $this->assertSame(5000, $draft->fresh()->paid_amount);
    }

    public function test_changing_amount_to_zero_on_update_requires_confirmation(): void
    {
        $expense = $this->createExpense();

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['paid_amount' => '0']))
            ->assertSessionHas('confirmations.amount');
        $this->assertSame(5000, $expense->fresh()->paid_amount);

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['paid_amount' => '0', 'confirm' => ['amount' => '1']]))
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $expense->fresh()->paid_amount);

        // 既に0円の記録を、金額を変えずに編集するときは再確認しない。
        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['paid_amount' => '0', 'notes' => '備考のみ変更']))
            ->assertSessionMissing('confirmations');
        $this->assertSame('備考のみ変更', $expense->fresh()->notes);
    }

    public function test_archived_masters_remain_usable_only_for_existing_references(): void
    {
        $expense = $this->createExpense();
        $this->aliceProvider->archive();
        $this->aliceMember->archive();

        // 既に参照している記録は、アーカイブ済みのままでも編集できる。
        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['notes' => 'アーカイブ後の編集']))
            ->assertSessionHasNoErrors();
        $this->assertSame('アーカイブ後の編集', $expense->fresh()->notes);

        $this->actingAs($this->alice)->get(route('expenses.edit', $expense))
            ->assertOk()
            ->assertSee('合成クリニック（アーカイブ済み）')
            ->assertSee('合成花子（アーカイブ済み）');

        // 新しい記録では選べない。
        $this->actingAs($this->alice)
            ->post(route('expenses.store'), $this->medicalPayload())
            ->assertSessionHasErrors(['family_member_id', 'medical_provider_id']);

        // 別のアーカイブ済みマスタへの付け替えも不可。
        $closed = $this->alice->medicalProviders()->create(['name' => '合成閉院', 'type' => 'hospital']);
        $closed->archive();
        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload(['medical_provider_id' => (string) $closed->id]))
            ->assertSessionHasErrors('medical_provider_id');

        // 一覧もアーカイブ済みマスタ名を（eager load で）表示できる。
        $this->actingAs($this->alice)->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('合成クリニック')
            ->assertSee('合成花子');
    }

    public function test_trash_restore_and_force_delete_flow(): void
    {
        $expense = $this->createExpense(['notes' => '合成ゴミ箱']);

        $this->actingAs($this->alice)->delete(route('expenses.destroy', $expense))
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHas('status', '医療費をゴミ箱へ移しました。ゴミ箱から復元できます。');

        $this->assertSoftDeleted($expense);
        $this->assertSame(0, MedicalExpense::query()->count());
        $this->actingAs($this->alice)->get(route('expenses.index'))->assertOk()->assertSee('ゴミ箱（1件）');
        $this->actingAs($this->alice)->get(route('expenses.edit', $expense))->assertNotFound();

        $this->actingAs($this->alice)->get(route('expenses.trash'))
            ->assertOk()
            ->assertSee('ゴミ箱')
            ->assertSee('合成クリニック')
            ->assertSee('完全に削除することを確認しました');

        // 復元
        $this->actingAs($this->alice)->post(route('expenses.restore', $expense))
            ->assertRedirect(route('expenses.edit', $expense))
            ->assertSessionHas('status', '医療費をゴミ箱から復元しました。');
        $this->assertNotSoftDeleted($expense);

        // 通常の（ゴミ箱にない）記録は完全削除も復元もできない。
        $this->actingAs($this->alice)->delete(route('expenses.force-destroy', $expense))->assertNotFound();
        $this->actingAs($this->alice)->post(route('expenses.restore', $expense))->assertNotFound();

        // 確定削除は確認が必須。
        $this->actingAs($this->alice)->delete(route('expenses.destroy', $expense));
        $this->actingAs($this->alice)->delete(route('expenses.force-destroy', $expense))
            ->assertSessionHas('confirmations.force_delete');
        $this->assertSoftDeleted($expense);

        $this->actingAs($this->alice)->delete(route('expenses.force-destroy', $expense), ['confirm' => ['force_delete' => '1']])
            ->assertRedirect(route('expenses.trash'))
            ->assertSessionHas('status', '医療費を完全に削除しました。');
        $this->assertDatabaseMissing('medical_expenses', ['id' => $expense->id]);
    }

    public function test_trash_view_lists_only_deleted_records(): void
    {
        $kept = $this->createExpense(['notes' => '残す記録']);
        $deleted = $this->createExpense(['notes' => '捨てる記録', 'paid_on' => '2026-04-01']);
        $deleted->delete();

        $response = $this->actingAs($this->alice)->get(route('expenses.trash'))->assertOk();
        $this->assertSame([$deleted->id], $response->viewData('expenses')->getCollection()->pluck('id')->all());

        $index = $this->actingAs($this->alice)->get(route('expenses.index'))->assertOk();
        $this->assertSame([$kept->id], $index->viewData('expenses')->getCollection()->pluck('id')->all());
    }

    public function test_owner_id_and_uuid_cannot_be_changed_through_the_form(): void
    {
        $expense = $this->createExpense();
        $uuid = $expense->uuid;

        $this->actingAs($this->alice)
            ->put(route('expenses.update', $expense), $this->medicalPayload([
                'owner_id' => $this->bob->id,
                'uuid' => (string) Str::uuid(),
            ]))
            ->assertSessionHasNoErrors();

        $fresh = $expense->fresh();
        $this->assertSame($this->alice->id, $fresh->owner_id);
        $this->assertSame($uuid, $fresh->uuid);
    }

    public function test_recorder_locks_owner_row_before_writing(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->actingAs($this->alice)->post(route('expenses.store'), $this->medicalPayload())->assertSessionHasNoErrors();

        $insert = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'insert into "medical_expenses"'));
        $lock = collect($queries)->search(fn (string $sql) => str_contains($sql, 'from "users" where "users"."id" = ?') || str_contains($sql, 'from "users" where "id" = ?'));

        $this->assertNotFalse($insert, 'insert が実行されている');
        $this->assertNotFalse($lock, '所有者行の取得（ロック）が実行されている');
        $this->assertLessThan($insert, $lock, '書き込みの前に所有者行をロックする');
    }
}
