<?php

namespace Tests\Feature\Masters;

use App\Models\FamilyMember;
use App\Models\MedicalProvider;
use App\Models\User;
use App\Rules\OwnedRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * 他の所有者のデータが取得・変更・表示・JSON で漏れないこと。
 */
class MasterIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private FamilyMember $aliceMember;

    private MedicalProvider $aliceProvider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = User::create(['name' => '所有者甲', 'email' => 'iso-a@example.test']);
        $this->bob = User::create(['name' => '所有者乙', 'email' => 'iso-b@example.test']);

        $this->aliceMember = $this->alice->familyMembers()->create(['name' => '甲の秘密家族', 'color' => '#123456']);
        $this->aliceProvider = $this->alice->medicalProviders()->create(['name' => '甲の秘密医院', 'type' => 'hospital']);
    }

    /** @return array<string, array{string, string}> */
    public static function masterKinds(): array
    {
        return [
            '家族' => ['family-members', 'aliceMember'],
            '医療機関' => ['medical-providers', 'aliceProvider'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('masterKinds')]
    public function test_other_owner_cannot_view_or_change(string $prefix, string $property): void
    {
        /** @var FamilyMember|MedicalProvider $target */
        $target = $this->{$property};
        $payload = ['name' => '乙が書き換え', 'color' => '#000000', 'type' => 'other'];

        $this->actingAs($this->bob)->get(route($prefix.'.edit', $target))
            ->assertNotFound()
            ->assertDontSee($target->name);

        $this->actingAs($this->bob)->put(route($prefix.'.update', $target), $payload)->assertNotFound();
        $this->actingAs($this->bob)->post(route($prefix.'.archive', $target))->assertNotFound();

        $target->archive();
        $this->actingAs($this->bob)->post(route($prefix.'.unarchive', $target))->assertNotFound();

        $target->refresh();
        $this->assertSame($this->alice->id, $target->owner_id);
        $this->assertStringStartsWith('甲の秘密', $target->name);
        $this->assertTrue($target->isArchived());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('masterKinds')]
    public function test_other_owner_id_and_missing_id_look_the_same(string $prefix, string $property): void
    {
        $target = $this->{$property};
        $missing = $target->id + 1000;

        $other = $this->actingAs($this->bob)->get(route($prefix.'.edit', $target));
        $absent = $this->actingAs($this->bob)->get(route($prefix.'.edit', $missing));

        $other->assertNotFound();
        $absent->assertNotFound();
        $this->assertSame($absent->getContent(), $other->getContent());

        $this->actingAs($this->bob)->get('/'.$prefix.'/abc/edit')->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('masterKinds')]
    public function test_list_search_and_candidates_do_not_leak(string $prefix, string $property): void
    {
        $target = $this->{$property};

        foreach (['active', 'archived', 'all'] as $status) {
            $this->actingAs($this->bob)->get(route($prefix.'.index', ['status' => $status, 'q' => '秘密']))
                ->assertOk()
                ->assertDontSee($target->name);
        }

        $this->actingAs($this->bob)
            ->getJson(route($prefix.'.candidates', ['q' => '甲の秘密', 'include_archived' => 1, 'selected' => $target->id]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('masterKinds')]
    public function test_other_owners_record_is_not_a_duplicate_candidate(string $prefix, string $property): void
    {
        $target = $this->{$property};

        $this->actingAs($this->bob)
            ->post(route($prefix.'.store'), ['name' => $target->name, 'color' => '#000000', 'type' => 'other'])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('duplicate_candidates');
    }

    public function test_owned_record_rule_rejects_other_owner_ids(): void
    {
        $bobMember = $this->bob->familyMembers()->create(['name' => '乙の家族', 'color' => '#000000']);
        $rules = ['family_member_id' => ['required', new OwnedRecord(FamilyMember::class, $this->bob)]];

        $this->assertTrue(Validator::make(['family_member_id' => (string) $bobMember->id], $rules)->passes());

        $validator = Validator::make(['family_member_id' => $this->aliceMember->id], $rules);
        $this->assertTrue($validator->fails());
        $this->assertStringNotContainsString('甲の秘密家族', $validator->errors()->first());

        $this->assertTrue(Validator::make(['family_member_id' => 'abc'], $rules)->fails());
        $this->assertTrue(Validator::make(['family_member_id' => ['1']], $rules)->fails());
    }

    public function test_select_component_never_shows_other_owners_record(): void
    {
        $this->bob->familyMembers()->create(['name' => '乙の家族', 'color' => '#000000']);

        $this->actingAs($this->bob)
            ->blade('<x-master-select kind="family" name="family_member_id" :selected="$selected" />', [
                'selected' => $this->aliceMember->id,
            ])
            ->assertSee('乙の家族')
            ->assertDontSee('甲の秘密家族');
    }
}
