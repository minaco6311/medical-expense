<?php

namespace Database\Seeders;

use App\Services\Auth\DemoAccounts;
use Illuminate\Database\Seeder;

/**
 * 合成データのみを投入する（実在の人物・医療情報は含めない）。
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('合成データの投入は local / testing 環境でのみ行います。');

            return;
        }

        foreach (array_keys(DemoAccounts::ACCOUNTS) as $key) {
            $user = DemoAccounts::user($key);
            $user->calendarYears()->firstOrCreate(['year' => (int) now()->year]);

            // 架空の家族・医療機関（合成データ）。
            $user->familyMembers()->firstOrCreate(['name' => '合成 本人'], ['color' => '#4a90d9']);
            $user->familyMembers()->firstOrCreate(['name' => '合成 家族'], ['color' => '#d94a7a']);
            $user->medicalProviders()->firstOrCreate(['name' => '合成クリニック'], ['type' => 'hospital']);
            $user->medicalProviders()->firstOrCreate(['name' => '合成薬局'], ['type' => 'pharmacy']);
        }
    }
}
