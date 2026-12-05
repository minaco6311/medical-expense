<?php

namespace Tests\Feature\Masters;

use App\Models\FamilyMember;
use App\Models\MedicalProvider;
use App\Models\User;
use App\Rules\OwnedRecord;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * 後続の記録テーブルから参照するための基盤（複合 FK・アーカイブ済みの参照・選択部品）。
 */
class MasterReferenceTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = User::create(['name' => '所有者甲', 'email' => 'ref-a@example.test']);
        $this->bob = User::create(['name' => '所有者乙', 'email' => 'ref-b@example.test']);
    }

    public function test_composite_foreign_key_allows_only_same_owner(): void
    {
        Schema::create('stage03_probe_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users');
            $table->unsignedBigInteger('family_member_id');
            $table->unsignedBigInteger('medical_provider_id');
            $table->foreign(['owner_id', 'family_member_id'])->references(['owner_id', 'id'])->on('family_members');
            $table->foreign(['owner_id', 'medical_provider_id'])->references(['owner_id', 'id'])->on('medical_providers');
        });

        $aliceMember = $this->alice->familyMembers()->create(['name' => '合成甲家族', 'color' => '#111111']);
        $aliceProvider = $this->alice->medicalProviders()->create(['name' => '合成甲医院', 'type' => 'hospital']);
        $bobMember = $this->bob->familyMembers()->create(['name' => '合成乙家族', 'color' => '#111111']);

        DB::table('stage03_probe_records')->insert([
            'owner_id' => $this->alice->id,
            'family_member_id' => $aliceMember->id,
            'medical_provider_id' => $aliceProvider->id,
        ]);
        $this->assertDatabaseCount('stage03_probe_records', 1);

        $this->expectException(QueryException::class);
        DB::table('stage03_probe_records')->insert([
            'owner_id' => $this->alice->id,
            'family_member_id' => $bobMember->id,
            'medical_provider_id' => $aliceProvider->id,
        ]);
    }

    public function test_selectable_scope_keeps_archived_selected_record(): void
    {
        $active = $this->alice->familyMembers()->create(['name' => '合成在籍', 'color' => '#111111']);
        $archived = $this->alice->familyMembers()->create(['name' => '合成退会', 'color' => '#111111']);
        $archived->archive();
        $bobMember = $this->bob->familyMembers()->create(['name' => '合成乙', 'color' => '#111111']);

        $ids = fn ($selected) => FamilyMember::query()->ownedBy($this->alice)->selectable($selected)->orderBy('id')->pluck('id')->all();

        $this->assertSame([$active->id], $ids(null));
        $this->assertSame([$active->id, $archived->id], $ids($archived->id));
        $this->assertSame([$active->id], $ids($bobMember->id));
    }

    public function test_owned_record_rule_handles_archived_records(): void
    {
        $provider = $this->alice->medicalProviders()->create(['name' => '合成閉院', 'type' => 'hospital']);
        $provider->archive();

        $newRecordRules = ['medical_provider_id' => [new OwnedRecord(MedicalProvider::class, $this->alice)]];
        $this->assertTrue(Validator::make(['medical_provider_id' => $provider->id], $newRecordRules)->fails());

        // 既存の記録が元々参照していたアーカイブ済みの ID は、過去記録の編集のため許可する。
        $pastRecordRules = ['medical_provider_id' => [new OwnedRecord(MedicalProvider::class, $this->alice, allowArchivedId: $provider->id)]];
        $this->assertTrue(Validator::make(['medical_provider_id' => $provider->id], $pastRecordRules)->passes());

        // 他の所有者は allowArchivedId を指定しても通らない。
        $bobRules = ['medical_provider_id' => [new OwnedRecord(MedicalProvider::class, $this->bob, allowArchivedId: $provider->id)]];
        $this->assertTrue(Validator::make(['medical_provider_id' => $provider->id], $bobRules)->fails());
    }

    public function test_select_component_shows_archived_only_when_selected(): void
    {
        $this->alice->medicalProviders()->create(['name' => '合成医院', 'type' => 'hospital']);
        $closed = $this->alice->medicalProviders()->create(['name' => '合成閉院', 'type' => 'hospital']);
        $closed->archive();

        $this->actingAs($this->alice)
            ->blade('<x-master-select kind="provider" name="medical_provider_id" />')
            ->assertSee('合成医院')
            ->assertDontSee('合成閉院')
            ->assertSee(route('medical-providers.candidates'), false);

        $this->actingAs($this->alice)
            ->blade('<x-master-select kind="provider" name="medical_provider_id" :selected="$id" required />', ['id' => $closed->id])
            ->assertSee('合成閉院（アーカイブ済み）')
            ->assertSee('value="'.$closed->id.'" selected', false);
    }

    public function test_rename_is_reflected_through_reference(): void
    {
        $member = $this->alice->familyMembers()->create(['name' => '合成旧名', 'color' => '#111111']);
        $referencedId = $member->id;

        $member->update(['name' => '合成新名']);
        $member->archive();

        $resolved = FamilyMember::query()->ownedBy($this->alice)->selectable($referencedId)->findOrFail($referencedId);
        $this->assertSame('合成新名', $resolved->name);
    }

    public function test_each_record_has_backup_uuid_unique_per_owner(): void
    {
        $member = $this->alice->familyMembers()->create(['name' => '合成甲', 'color' => '#111111']);

        // 復元時は所有者ごとに同じ uuid を再利用できる（別の所有者なら衝突しない）。
        $restored = $this->bob->familyMembers()->make(['name' => '合成甲', 'color' => '#111111']);
        $restored->forceFill(['uuid' => $member->uuid])->save();
        $this->assertSame($member->uuid, $restored->uuid);

        $this->expectException(QueryException::class);
        $duplicate = $this->alice->familyMembers()->make(['name' => '合成甲2', 'color' => '#111111']);
        $duplicate->forceFill(['uuid' => $member->uuid])->save();
    }

    public function test_seeder_creates_synthetic_masters(): void
    {
        $this->seed();

        $user = User::query()->where('email', 'demo-a@example.test')->sole();
        $this->assertSame(4, $user->familyMembers()->count());
        $this->assertSame(6, $user->medicalProviders()->count());

        $this->seed(); // 再実行しても増えない
        $this->assertSame(4, $user->familyMembers()->count());
    }
}
