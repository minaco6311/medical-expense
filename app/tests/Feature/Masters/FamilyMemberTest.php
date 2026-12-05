<?php

namespace Tests\Feature\Masters;

use App\Models\FamilyMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class FamilyMemberTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = User::create(['name' => '所有者甲', 'email' => 'family-a@example.test']);
        $this->bob = User::create(['name' => '所有者乙', 'email' => 'family-b@example.test']);
    }

    public function test_guest_cannot_access(): void
    {
        $this->get(route('family-members.index'))->assertRedirect(route('login'));
        $this->getJson(route('family-members.candidates'))->assertUnauthorized();
    }

    public function test_navigation_links_are_shown(): void
    {
        $this->actingAs($this->alice)->get(route('settings'))
            ->assertOk()
            ->assertSee(route('family-members.index'), false)
            ->assertSee(route('medical-providers.index'), false);
    }

    public function test_create_form_is_japanese(): void
    {
        $this->actingAs($this->alice)->get(route('family-members.create'))
            ->assertOk()
            ->assertSee('家族の追加')
            ->assertSee('Excel用名称')
            ->assertSee('表示色');
    }

    public function test_store_creates_record_for_logged_in_owner(): void
    {
        $this->actingAs($this->alice)
            ->post(route('family-members.store'), [
                'name' => '　合成　 花子 ',
                'excel_name' => '合成花子',
                'color' => '#AABBCC',
                'owner_id' => $this->bob->id, // 無視される
            ])
            ->assertRedirect(route('family-members.index'))
            ->assertSessionHas('status', '家族「合成 花子」を登録しました。');

        $member = FamilyMember::query()->sole();
        $this->assertSame($this->alice->id, $member->owner_id);
        $this->assertSame('合成 花子', $member->name);
        $this->assertSame('合成花子', $member->excel_name);
        $this->assertSame('合成花子', $member->normalized_name);
        $this->assertSame('#aabbcc', $member->color);
        $this->assertNull($member->archived_at);
        $this->assertTrue(Str::isUuid($member->uuid));
    }

    public function test_excel_name_is_optional_and_falls_back_to_name(): void
    {
        $this->actingAs($this->alice)
            ->post(route('family-members.store'), ['name' => '合成一郎', 'excel_name' => '', 'color' => '#112233'])
            ->assertSessionHasNoErrors();

        $member = FamilyMember::query()->sole();
        $this->assertNull($member->excel_name);
        $this->assertSame('合成一郎', $member->excelLabel());
    }

    public function test_excel_name_length_is_not_limited_to_excel_rules_on_input(): void
    {
        // Excel 側の上限（シート名 31 文字など）は出力時に確認するため、入力時は保存できる。
        $long = str_repeat('長', 120);

        $this->actingAs($this->alice)
            ->post(route('family-members.store'), ['name' => '合成二郎', 'excel_name' => $long, 'color' => '#112233'])
            ->assertSessionHasNoErrors();

        $this->assertSame($long, FamilyMember::query()->sole()->excel_name);
    }

    public function test_validation_errors_are_japanese(): void
    {
        $this->actingAs($this->alice)
            ->from(route('family-members.create'))
            ->post(route('family-members.store'), ['name' => '　', 'color' => 'red'])
            ->assertRedirect(route('family-members.create'))
            ->assertSessionHasErrors([
                'name' => '名前を入力してください。',
                'color' => '表示色の形式が正しくありません。',
            ]);

        $this->actingAs($this->alice)
            ->post(route('family-members.store'), ['name' => str_repeat('あ', 101), 'color' => '#000000'])
            ->assertSessionHasErrors(['name' => '名前は100文字以内で入力してください。']);

        $this->actingAs($this->alice)
            ->post(route('family-members.store'), ['name' => "合成\n改行", 'color' => '#000000'])
            ->assertSessionHasErrors('name');

        $this->assertDatabaseCount('family_members', 0);
    }

    public function test_update_with_rename_message(): void
    {
        $member = $this->alice->familyMembers()->create(['name' => '合成 花子', 'color' => '#111111']);
        $uuid = $member->uuid;

        $this->actingAs($this->alice)
            ->put(route('family-members.update', $member), ['name' => '合成 はなこ', 'color' => '#222222'])
            ->assertRedirect(route('family-members.edit', $member))
            ->assertSessionHas('status', '家族の名前を「合成 花子」から「合成 はなこ」に変更しました。過去の記録にも新しい名前で表示されます。');

        $member->refresh();
        $this->assertSame('合成 はなこ', $member->name);
        $this->assertSame('合成はなこ', $member->normalized_name);
        $this->assertSame('#222222', $member->color);
        $this->assertSame($uuid, $member->uuid);
    }

    public function test_update_without_rename_has_plain_message(): void
    {
        $member = $this->alice->familyMembers()->create(['name' => '合成 花子', 'color' => '#111111']);

        $this->actingAs($this->alice)
            ->put(route('family-members.update', $member), ['name' => '合成 花子', 'color' => '#333333'])
            ->assertSessionHas('status', '家族「合成 花子」を更新しました。');
    }

    public function test_edit_form_mentions_rename_effect(): void
    {
        $member = $this->alice->familyMembers()->create(['name' => '合成 花子', 'color' => '#111111']);

        $this->actingAs($this->alice)->get(route('family-members.edit', $member))
            ->assertOk()
            ->assertSee('合成 花子')
            ->assertSee('名前を変更すると、過去の記録にも新しい名前で表示されます。');
    }

    public function test_archive_and_unarchive(): void
    {
        $member = $this->alice->familyMembers()->create(['name' => '合成退会者', 'color' => '#111111']);
        $this->alice->familyMembers()->create(['name' => '合成在籍者', 'color' => '#111111']);

        $this->actingAs($this->alice)
            ->post(route('family-members.archive', $member))
            ->assertRedirect(route('family-members.index'))
            ->assertSessionHas('status', '家族「合成退会者」をアーカイブしました。新しい記録の選択肢には出ませんが、過去の記録からは引き続き参照できます。');

        // フラッシュメッセージを消費しておく（以降の一覧の表示確認のため）。
        $this->actingAs($this->alice)->get(route('home'))->assertSee('アーカイブしました');

        $this->assertTrue($member->refresh()->isArchived());
        $this->assertDatabaseHas('family_members', ['id' => $member->id]); // 削除されない

        $this->actingAs($this->alice)->get(route('family-members.index'))
            ->assertSee('合成在籍者')
            ->assertDontSee('合成退会者');

        $this->actingAs($this->alice)->get(route('family-members.index', ['status' => 'archived']))
            ->assertSee('合成退会者')
            ->assertDontSee('合成在籍者');

        $this->actingAs($this->alice)->get(route('family-members.index', ['status' => 'all']))
            ->assertSee('合成退会者')
            ->assertSee('合成在籍者');

        $this->actingAs($this->alice)
            ->post(route('family-members.unarchive', $member))
            ->assertRedirect(route('family-members.edit', $member));

        $this->assertFalse($member->refresh()->isArchived());
    }

    public function test_archived_record_can_still_be_edited(): void
    {
        $member = $this->alice->familyMembers()->create(['name' => '合成退会者', 'color' => '#111111']);
        $member->archive();

        $this->actingAs($this->alice)->get(route('family-members.edit', $member))
            ->assertOk()
            ->assertSee('アーカイブ済みです')
            ->assertSee('アーカイブを解除する');

        $this->actingAs($this->alice)
            ->put(route('family-members.update', $member), ['name' => '合成退会者', 'color' => '#999999'])
            ->assertSessionHasNoErrors();

        $this->assertTrue($member->refresh()->isArchived());
        $this->assertSame('#999999', $member->color);
    }

    public function test_duplicate_requires_explicit_confirmation(): void
    {
        $this->alice->familyMembers()->create(['name' => 'ヤマダ Taro', 'color' => '#111111']);
        $input = ['name' => 'ﾔﾏﾀﾞ　ＴＡＲＯ', 'color' => '#222222'];

        $this->actingAs($this->alice)
            ->from(route('family-members.create'))
            ->post(route('family-members.store'), $input)
            ->assertRedirect(route('family-members.create'))
            ->assertSessionHasErrors('name')
            ->assertSessionHas('duplicate_key', 'ヤマダtaro')
            ->assertSessionHas('duplicate_candidates');
        $this->assertDatabaseCount('family_members', 1);

        // 候補と確認チェックボックスがフォームに表示される。
        $this->actingAs($this->alice)->get(route('family-members.create'))
            ->assertSee('同じ名前の登録候補')
            ->assertSee('ヤマダ Taro')
            ->assertSee('name="confirm_duplicate"', false)
            ->assertSee('value="ヤマダtaro"', false);

        // 別の名前に対する確認値では保存されない。
        $this->actingAs($this->alice)
            ->from(route('family-members.create'))
            ->post(route('family-members.store'), [...$input, 'confirm_duplicate' => '別人'])
            ->assertSessionHasErrors('name');
        $this->assertDatabaseCount('family_members', 1);

        // 明示確認後は別件として保存する。
        $this->actingAs($this->alice)
            ->post(route('family-members.store'), [...$input, 'confirm_duplicate' => 'ヤマダtaro'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('family-members.index'));

        $this->assertSame(2, $this->alice->familyMembers()->where('normalized_name', 'ヤマダtaro')->count());
    }

    public function test_archived_records_are_also_duplicate_candidates(): void
    {
        $this->alice->familyMembers()->create(['name' => '合成三郎', 'color' => '#111111'])->archive();

        $this->actingAs($this->alice)
            ->from(route('family-members.create'))
            ->post(route('family-members.store'), ['name' => '合成三郎', 'color' => '#111111'])
            ->assertSessionHasErrors('name');

        $this->actingAs($this->alice)->get(route('family-members.create'))
            ->assertSee('合成三郎')
            ->assertSee('（アーカイブ済み）');
    }

    public function test_rename_to_existing_name_requires_confirmation(): void
    {
        $this->alice->familyMembers()->create(['name' => '合成四郎', 'color' => '#111111']);
        $other = $this->alice->familyMembers()->create(['name' => '合成五郎', 'color' => '#111111']);

        $this->actingAs($this->alice)
            ->from(route('family-members.edit', $other))
            ->put(route('family-members.update', $other), ['name' => '合成　四郎', 'color' => '#111111'])
            ->assertRedirect(route('family-members.edit', $other))
            ->assertSessionHasErrors('name');
        $this->assertSame('合成五郎', $other->refresh()->name);

        $this->actingAs($this->alice)
            ->put(route('family-members.update', $other), ['name' => '合成　四郎', 'color' => '#111111', 'confirm_duplicate' => '合成四郎'])
            ->assertSessionHasNoErrors();
        $this->assertSame('合成 四郎', $other->refresh()->name);

        // 名前の正規化キーが変わらない更新では再確認を求めない。
        $this->actingAs($this->alice)
            ->put(route('family-members.update', $other), ['name' => '合成 四郎', 'color' => '#444444'])
            ->assertSessionHasNoErrors();
    }

    public function test_other_owners_same_name_is_not_a_duplicate(): void
    {
        $this->bob->familyMembers()->create(['name' => '合成六郎', 'color' => '#111111']);

        $this->actingAs($this->alice)
            ->post(route('family-members.store'), ['name' => '合成六郎', 'color' => '#111111'])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('duplicate_candidates');
    }

    public function test_unicode_search_in_list_and_candidates(): void
    {
        $this->alice->familyMembers()->create(['name' => 'ヤマダ Taro', 'color' => '#111111']);
        $this->alice->familyMembers()->create(['name' => '合成 花子', 'color' => '#111111']);

        $this->actingAs($this->alice)->get(route('family-members.index', ['q' => 'ﾔﾏﾀﾞ ｔａ']))
            ->assertOk()
            ->assertSee('ヤマダ Taro')
            ->assertDontSee('合成 花子');

        $this->actingAs($this->alice)->getJson(route('family-members.candidates', ['q' => '合成　花']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', '合成 花子')
            ->assertJsonPath('data.0.color', '#111111')
            ->assertJsonPath('data.0.exact_match', false);

        $this->actingAs($this->alice)->getJson(route('family-members.candidates', ['q' => 'ヤマダＴＡＲＯ']))
            ->assertJsonPath('data.0.exact_match', true);
    }

    public function test_like_wildcards_are_literal(): void
    {
        $this->alice->familyMembers()->create(['name' => '合成_A', 'color' => '#111111']);
        $this->alice->familyMembers()->create(['name' => '合成BA', 'color' => '#111111']);

        $this->actingAs($this->alice)->getJson(route('family-members.candidates', ['q' => '%']))
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->alice)->getJson(route('family-members.candidates', ['q' => '_a']))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', '合成_A');
    }

    public function test_candidates_order_exact_then_prefix(): void
    {
        $this->alice->familyMembers()->create(['name' => '別合成', 'color' => '#111111']);
        $this->alice->familyMembers()->create(['name' => '合成の人', 'color' => '#111111']);
        $this->alice->familyMembers()->create(['name' => '合成', 'color' => '#111111']);

        $names = $this->actingAs($this->alice)
            ->getJson(route('family-members.candidates', ['q' => '合成']))
            ->json('data.*.name');

        $this->assertSame(['合成', '合成の人', '別合成'], $names);
    }

    public function test_candidates_exclude_archived_unless_selected_or_requested(): void
    {
        $archived = $this->alice->familyMembers()->create(['name' => '合成退会者', 'color' => '#111111']);
        $archived->archive();
        $this->alice->familyMembers()->create(['name' => '合成在籍者', 'color' => '#111111']);

        $this->actingAs($this->alice)->getJson(route('family-members.candidates'))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', '合成在籍者');

        $this->actingAs($this->alice)->getJson(route('family-members.candidates', ['selected' => $archived->id]))
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->alice)->getJson(route('family-members.candidates', ['include_archived' => 1, 'q' => '退会']))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.archived', true);
    }

    public function test_uuid_is_unique_and_immutable(): void
    {
        $first = $this->alice->familyMembers()->create(['name' => '合成七郎', 'color' => '#111111']);
        $second = $this->alice->familyMembers()->create(['name' => '合成八郎', 'color' => '#111111']);

        $this->assertNotSame($first->uuid, $second->uuid);

        $this->expectException(LogicException::class);
        $first->forceFill(['uuid' => (string) Str::uuid()])->save();
    }

    public function test_uuid_and_normalized_name_are_not_mass_assignable(): void
    {
        $this->assertNotContains('uuid', (new FamilyMember)->getFillable());
        $this->assertNotContains('owner_id', (new FamilyMember)->getFillable());
        $this->assertNotContains('normalized_name', (new FamilyMember)->getFillable());
        $this->assertNotContains('archived_at', (new FamilyMember)->getFillable());
    }
}
