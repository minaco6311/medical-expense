<?php

namespace Database\Seeders;

use App\Enums\ExpenseCategory;
use App\Enums\ExpenseStatus;
use App\Enums\MedicalProviderType;
use App\Models\FamilyMember;
use App\Services\Auth\DemoAccounts;
use App\Services\Expenses\ExpenseRecorder;
use App\Support\NameNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class BrowserDemoSeeder extends Seeder
{
    private const YEAR = 2026;

    private const FAMILIES = [
        '本人' => '#FF72C6', '家族A' => '#A4F51B', '家族B' => '#00E5F5', '家族C' => '#CB9CFF',
    ];

    private const PROVIDERS = [
        '眼科' => MedicalProviderType::Hospital, '歯科' => MedicalProviderType::Dental,
        '皮膚科' => MedicalProviderType::Hospital, '内科' => MedicalProviderType::Hospital,
        'A薬局' => MedicalProviderType::Pharmacy, 'B薬局' => MedicalProviderType::Pharmacy,
    ];

    private const EXPENSES = [
        ['01-15', '本人', '眼科', 2500], ['02-08', '家族A', '内科', 1800],
        ['02-08', '家族A', 'A薬局', 1200], ['03-21', '家族B', '歯科', 3500],
        ['04-12', '家族C', '皮膚科', 1600], ['04-12', '家族C', 'B薬局', 900],
        ['06-05', '本人', '歯科', 4200], ['08-18', '家族B', '眼科', 2800],
        ['10-23', '家族A', '皮膚科', 2100], ['12-03', '本人', '内科', 2400],
    ];

    public function run(ExpenseRecorder $recorder): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($recorder): void {
            $owner = DemoAccounts::user('a');
            $recorder->lockOwner($owner);
            $owner->refresh();
            if ($owner->google_sub !== null || $owner->email_verified_at !== null) {
                throw new RuntimeException('合成アカウントを特定できなかったため、投入を停止しました。');
            }

            $owner->calendarYears()->firstOrCreate(['year' => self::YEAR]);
            $families = $providers = [];
            foreach (self::FAMILIES as $name => $color) {
                $families[$name] = $this->master($owner->familyMembers(), 'family', $name, [
                    'color' => FamilyMember::displayColor($color),
                ]);
            }
            foreach (self::PROVIDERS as $name => $type) {
                $providers[$name] = $this->master($owner->medicalProviders(), 'provider', $name, ['type' => $type->value]);
            }

            foreach (self::EXPENSES as [$date, $family, $provider, $amount]) {
                $uuid = $this->id('expense', "$date/$family/$provider");
                if ($owner->medicalExpenses()->withTrashed()->where('uuid', $uuid)->exists()) {
                    continue;
                }
                $kind = self::PROVIDERS[$provider] === MedicalProviderType::Pharmacy
                    ? ExpenseCategory::Medicine : ExpenseCategory::Treatment;
                $owner->medicalExpenses()->make([
                    'family_member_id' => $families[$family]->getKey(),
                    'medical_provider_id' => $providers[$provider]->getKey(),
                    'paid_on' => self::YEAR.'-'.$date,
                    'paid_amount' => $amount,
                    'eligible_amount' => $amount,
                    'categories' => [$kind->value],
                    'status' => ExpenseStatus::Confirmed,
                    'notes' => 'ブラウザ確認用の合成データ',
                ])->forceFill(['uuid' => $uuid])->save();
            }
        });
    }

    private function master(HasMany $relation, string $group, string $name, array $values): Model
    {
        $uuid = $this->id($group, $name);
        $existing = (clone $relation)->where('uuid', $uuid)->first();
        if ($existing !== null) {
            return $existing;
        }
        if ((clone $relation)->where('normalized_name', NameNormalizer::normalize($name))->exists()) {
            throw new RuntimeException('同じ名前の既存データがあるため、確認用データの投入を停止しました。');
        }

        $record = $relation->make(['name' => $name, 'excel_name' => $name] + $values);
        $record->forceFill(['uuid' => $uuid])->save();

        return $record;
    }

    private function id(string $group, string $key): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'urn:medical-expense:browser-demo:'.self::YEAR.":$group:$key")->toString();
    }
}
