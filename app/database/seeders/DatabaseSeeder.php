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
            DemoAccounts::user($key)->calendarYears()->firstOrCreate(['year' => (int) now()->year]);
        }
    }
}
