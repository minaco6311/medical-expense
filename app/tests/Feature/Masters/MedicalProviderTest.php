<?php

namespace Tests\Feature\Masters;

use App\Enums\MedicalProviderType;
use App\Models\MedicalProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MedicalProviderTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = User::create(['name' => '所有者甲', 'email' => 'provider-a@example.test']);
    }

    public function test_create_form_lists_all_types_in_japanese(): void
    {
        $response = $this->actingAs($this->alice)->get(route('medical-providers.create'))
            ->assertOk()
            ->assertSee('医療機関の追加');

        foreach (MedicalProviderType::cases() as $type) {
            $response->assertSee('value="'.$type->value.'"', false)->assertSee($type->label());
        }
    }

    public function test_store_with_type(): void
    {
        $this->actingAs($this->alice)
            ->post(route('medical-providers.store'), [
                'name' => '合成ﾃﾞﾝﾀﾙ ｸﾘﾆｯｸ',
                'excel_name' => '合成歯科',
                'type' => 'dental',
            ])
            ->assertRedirect(route('medical-providers.index'))
            ->assertSessionHasNoErrors();

        $provider = MedicalProvider::query()->sole();
        $this->assertSame($this->alice->id, $provider->owner_id);
        $this->assertSame(MedicalProviderType::Dental, $provider->type);
        $this->assertSame('合成ﾃﾞﾝﾀﾙ ｸﾘﾆｯｸ', $provider->name); // 表示名は入力どおり保持
        $this->assertSame('合成デンタルクリニック', $provider->normalized_name);
        $this->assertSame('合成歯科', $provider->excelLabel());
        $this->assertTrue(Str::isUuid($provider->uuid));
    }

    public function test_invalid_type_is_rejected(): void
    {
        $this->actingAs($this->alice)
            ->post(route('medical-providers.store'), ['name' => '合成病院', 'type' => 'spa'])
            ->assertSessionHasErrors(['type' => '種別を選択肢から選んでください。']);

        $this->actingAs($this->alice)
            ->post(route('medical-providers.store'), ['name' => '合成病院'])
            ->assertSessionHasErrors(['type' => '種別を入力してください。']);

        $this->assertDatabaseCount('medical_providers', 0);
    }

    public function test_update_archive_and_unarchive(): void
    {
        $provider = $this->alice->medicalProviders()->create(['name' => '合成薬局', 'type' => 'pharmacy']);

        $this->actingAs($this->alice)
            ->put(route('medical-providers.update', $provider), ['name' => '合成調剤薬局', 'type' => 'pharmacy'])
            ->assertSessionHas('status', '医療機関の名前を「合成薬局」から「合成調剤薬局」に変更しました。過去の記録にも新しい名前で表示されます。');

        $this->actingAs($this->alice)->post(route('medical-providers.archive', $provider))
            ->assertRedirect(route('medical-providers.index'));
        $this->assertTrue($provider->refresh()->isArchived());

        $this->actingAs($this->alice)->post(route('medical-providers.unarchive', $provider));
        $this->assertFalse($provider->refresh()->isArchived());
        $this->assertSame('合成調剤薬局', $provider->name);
    }

    public function test_list_shows_type_label_and_search(): void
    {
        $this->alice->medicalProviders()->create(['name' => '合成バス', 'type' => 'transit']);
        $this->alice->medicalProviders()->create(['name' => 'ＡＢＣ合成病院', 'type' => 'hospital']);

        $this->actingAs($this->alice)->get(route('medical-providers.index'))
            ->assertOk()
            ->assertSee('交通機関')
            ->assertSee('病院・診療所');

        $this->actingAs($this->alice)->get(route('medical-providers.index', ['q' => 'abc']))
            ->assertSee('ＡＢＣ合成病院')
            ->assertDontSee('合成バス');

        $this->actingAs($this->alice)->getJson(route('medical-providers.candidates', ['q' => 'ﾊﾞｽ']))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'transit')
            ->assertJsonPath('data.0.type_label', '交通機関');
    }

    public function test_duplicate_confirmation(): void
    {
        $this->alice->medicalProviders()->create(['name' => '合成クリニック', 'type' => 'hospital']);

        $this->actingAs($this->alice)
            ->from(route('medical-providers.create'))
            ->post(route('medical-providers.store'), ['name' => '合成 ｸﾘﾆｯｸ', 'type' => 'dental'])
            ->assertSessionHasErrors('name')
            ->assertSessionHas('duplicate_key', '合成クリニック');

        $this->actingAs($this->alice)
            ->post(route('medical-providers.store'), ['name' => '合成 ｸﾘﾆｯｸ', 'type' => 'dental', 'confirm_duplicate' => '合成クリニック'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('medical_providers', 2);
    }
}
