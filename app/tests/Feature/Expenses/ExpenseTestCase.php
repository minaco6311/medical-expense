<?php

namespace Tests\Feature\Expenses;

use App\Models\FamilyMember;
use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 医療費・交通費テストの共通基盤（合成データのみ）。alice / bob は別の所有者。
 */
abstract class ExpenseTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $alice;

    protected User $bob;

    protected FamilyMember $aliceMember;

    protected MedicalProvider $aliceProvider;

    protected FamilyMember $bobMember;

    protected MedicalProvider $bobProvider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = User::create(['name' => '所有者甲', 'email' => 'expense-a@example.test']);
        $this->bob = User::create(['name' => '所有者乙', 'email' => 'expense-b@example.test']);

        $this->aliceMember = $this->alice->familyMembers()->create(['name' => '合成花子', 'color' => '#111111']);
        $this->aliceProvider = $this->alice->medicalProviders()->create(['name' => '合成クリニック', 'type' => 'hospital']);
        $this->bobMember = $this->bob->familyMembers()->create(['name' => '合成太郎', 'color' => '#222222']);
        $this->bobProvider = $this->bob->medicalProviders()->create(['name' => '合成病院', 'type' => 'hospital']);
    }

    /** 確定・医療費のフォーム入力（alice 用）。 */
    protected function medicalPayload(array $overrides = []): array
    {
        return array_merge([
            'kind' => 'medical',
            'status' => 'confirmed',
            'family_member_id' => (string) $this->aliceMember->id,
            'medical_provider_id' => (string) $this->aliceProvider->id,
            'paid_on' => '2026-03-05',
            'paid_amount' => '5000',
            'eligible_amount' => '',
            'excluded' => '0',
            'categories' => ['treatment'],
            'notes' => '合成メモ',
            'request_id' => (string) Str::uuid(),
        ], $overrides);
    }

    /** 確定・交通費のフォーム入力（alice 用）。 */
    protected function transitPayload(array $overrides = []): array
    {
        if (! array_key_exists('medical_provider_id', $overrides)) {
            $provider = $this->alice->medicalProviders()->firstOrCreate(['name' => '合成バス', 'type' => 'transit']);
            $overrides['medical_provider_id'] = (string) $provider->id;
        }

        return $this->medicalPayload(array_merge([
            'kind' => 'transit',
            'transit_route' => '合成駅〜合成病院前',
            'transit_direction' => 'round_trip',
            'paid_amount' => '640',
            'categories' => ['other'],
            'notes' => '合成の通院',
        ], $overrides));
    }

    /** モデルで直接作る（検証を通さない前提データ用）。既定は alice の確定済み医療費。 */
    protected function createExpense(array $attributes = [], ?User $owner = null): MedicalExpense
    {
        $owner ??= $this->alice;
        $member = $owner->is($this->bob) ? $this->bobMember : $this->aliceMember;
        $provider = $owner->is($this->bob) ? $this->bobProvider : $this->aliceProvider;

        return $owner->medicalExpenses()->create(array_merge([
            'family_member_id' => $member->id,
            'medical_provider_id' => $provider->id,
            'paid_on' => '2026-03-05',
            'paid_amount' => 5000,
            'categories' => ['treatment'],
            'kind' => 'medical',
            'status' => 'confirmed',
        ], $attributes));
    }

    protected function registerYear(int $year, bool $filed = false, ?User $owner = null): void
    {
        $model = ($owner ?? $this->alice)->calendarYears()->create(['year' => $year]);
        if ($filed) {
            $model->markFiled();
        }
    }
}
