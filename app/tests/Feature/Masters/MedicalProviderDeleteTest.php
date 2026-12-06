<?php

namespace Tests\Feature\Masters;

use App\Models\MedicalProvider;
use Tests\Feature\Expenses\ExpenseTestCase;

/** 設定の医療機関一覧・編集画面からの削除（記録で使われていない医療機関だけ）。 */
class MedicalProviderDeleteTest extends ExpenseTestCase
{
    private function unused(string $name = '見本さくら薬局'): MedicalProvider
    {
        return $this->alice->medicalProviders()->create(['name' => $name, 'type' => 'pharmacy']);
    }

    public function test_unused_provider_shows_a_delete_button_and_is_deleted_after_confirmation(): void
    {
        $provider = $this->unused();

        $this->actingAs($this->alice)->get(route('medical-providers.index'))
            ->assertOk()
            ->assertSee('button button-danger-outline', false)
            ->assertSee('action="'.route('medical-providers.destroy', $provider).'"', false)
            ->assertSee('「見本さくら薬局」を削除する');
        $this->get(route('medical-providers.edit', $provider))->assertOk()->assertSee('action="'.route('medical-providers.destroy', $provider).'"', false);

        $this->delete(route('medical-providers.destroy', $provider))
            ->assertRedirect(route('medical-providers.edit', $provider))
            ->assertSessionHasErrors('confirm_delete');
        $this->assertModelExists($provider);

        $this->delete(route('medical-providers.destroy', $provider), ['confirm_delete' => '1'])
            ->assertRedirect(route('medical-providers.index'))
            ->assertSessionHas('status', '医療機関「見本さくら薬局」を削除しました。');
        $this->assertModelMissing($provider);
    }

    public function test_provider_used_by_a_record_or_a_trashed_record_cannot_be_deleted(): void
    {
        $expense = $this->createExpense(['medical_provider_id' => $this->aliceProvider->id]);

        $this->actingAs($this->alice)->get(route('medical-providers.index'))
            ->assertSee('1件の記録で使用中のため削除できません')
            ->assertDontSee('action="'.route('medical-providers.destroy', $this->aliceProvider).'"', false);

        $this->delete(route('medical-providers.destroy', $this->aliceProvider), ['confirm_delete' => '1'])
            ->assertRedirect(route('medical-providers.edit', $this->aliceProvider))
            ->assertSessionHasErrors('confirm_delete');
        $this->assertModelExists($this->aliceProvider);

        // ゴミ箱の記録が参照していても削除しない（復元できなくなるため）。
        $expense->delete();
        $this->delete(route('medical-providers.destroy', $this->aliceProvider), ['confirm_delete' => '1'])->assertSessionHasErrors('confirm_delete');
        $this->assertModelExists($this->aliceProvider);
        $this->assertSame($this->aliceProvider->id, $expense->fresh()->medical_provider_id);
    }

    public function test_other_owners_provider_cannot_be_deleted_and_family_members_have_no_delete(): void
    {
        $this->actingAs($this->bob)
            ->delete(route('medical-providers.destroy', $this->unused()), ['confirm_delete' => '1'])
            ->assertNotFound();
        $this->assertSame(2, MedicalProvider::query()->ownedBy($this->alice)->count());

        $this->actingAs($this->alice)->get(route('family-members.index'))->assertOk()->assertDontSee('master-delete', false);
    }

    public function test_deleted_provider_can_be_registered_again_and_edit_still_works(): void
    {
        $provider = $this->unused();
        $this->actingAs($this->alice)->put(route('medical-providers.update', $provider), ['name' => '見本さくら薬局 駅前店', 'type' => 'pharmacy'])
            ->assertRedirect();
        $this->assertSame('見本さくら薬局 駅前店', $provider->fresh()->name, '使用件数の集計列は保存されない');

        $this->delete(route('medical-providers.destroy', $provider), ['confirm_delete' => '1'])->assertRedirect(route('medical-providers.index'));
        $this->post(route('medical-providers.store'), ['name' => '見本さくら薬局 駅前店', 'type' => 'pharmacy'])->assertRedirect();
        $this->assertSame(1, MedicalProvider::query()->ownedBy($this->alice)->where('name', '見本さくら薬局 駅前店')->count());
    }
}
