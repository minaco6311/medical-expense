<?php

namespace Tests\Feature;

use App\Services\Auth\DemoAccounts;
use App\Services\Expenses\ExpenseSearch;
use App\Services\Reports\ExpenseSummary;
use Database\Seeders\BrowserDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BrowserDemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_sample_seeding_is_idempotent_and_matches_the_requested_totals(): void
    {
        $other = DemoAccounts::user('b');
        $member = $other->familyMembers()->create(['name' => '別所有者の合成家族']);
        $this->seed(BrowserDemoSeeder::class);
        $this->seed(BrowserDemoSeeder::class);

        $owner = DemoAccounts::user('a');
        $families = $owner->familyMembers()->orderBy('id')->get();
        $this->assertSame([
            '本人' => '#FF72C6', '家族A' => '#A4F51B', '家族B' => '#00E5F5', '家族C' => '#CB9CFF',
        ], $families->pluck('color', 'name')->all());
        $this->assertSame($families->pluck('name')->all(), $families->pluck('excel_name')->all());
        $providers = $owner->medicalProviders()->get()->keyBy('name');
        $this->assertSame('dental', $providers['歯科']->type->value);
        $this->assertSame('pharmacy', $providers['A薬局']->type->value);
        $this->assertSame('hospital', $providers['眼科']->type->value);
        $this->assertSame($member->getKey(), $other->familyMembers()->sole()->getKey());
        $this->assertSame(10, $owner->medicalExpenses()->withTrashed()->count());

        $summary = app(ExpenseSummary::class)->summarize($owner, 2026);
        $this->assertSame([10, 23000, 0, 23000], array_map(
            fn (string $key) => $summary['totals'][$key], ['count', 'paid', 'applied', 'net'],
        ));
        $tuple = static fn (array $row): array => [$row['count'], $row['net']];
        $this->assertSame(
            ['本人' => [3, 9100], '家族A' => [3, 5100], '家族B' => [2, 6300], '家族C' => [2, 2500]],
            array_combine(array_column($summary['by_family'], 'name'), array_map($tuple, $summary['by_family'])),
        );
        $this->assertSame(
            ['眼科' => [2, 5300], '歯科' => [2, 7700], '皮膚科' => [2, 3700], '内科' => [2, 4200], 'A薬局' => [1, 1200], 'B薬局' => [1, 900]],
            array_combine(array_column($summary['by_provider'], 'name'), array_map($tuple, $summary['by_provider'])),
        );
        $this->assertSame([2500, 3000, 3500, 2500, 0, 4200, 0, 2800, 0, 2100, 0, 2400], array_column($summary['by_month'], 'net'));
        $this->assertCount(10, $summary['by_family_provider']);
        $this->assertSame([['name' => '家族A', 'color' => '#A4F51B', 'net' => 3000]], $summary['by_month'][1]['family_net']);

        $person = $families->firstWhere('name', '家族A');
        $filters = ['year' => '2026', 'month' => '2', 'family_member_id' => (string) $person->id,
            'medical_provider_id' => (string) $providers['A薬局']->id];
        $combined = app(ExpenseSummary::class)->summarize($owner, 2026, $filters);
        $this->assertSame([1, 1200], $tuple($combined['totals']));
        $this->assertSame(1200, (new ExpenseSearch($owner, $filters + ['q' => '薬局']))->query()->sole()->paid_amount);
    }
}
