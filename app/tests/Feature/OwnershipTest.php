<?php

namespace Tests\Feature;

use App\Models\CalendarYear;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class OwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = User::create(['name' => '合成A', 'email' => 'owner-a@example.test']);
        $this->bob = User::create(['name' => '合成B', 'email' => 'owner-b@example.test']);
    }

    public function test_year_is_unique_per_owner(): void
    {
        $this->alice->calendarYears()->create(['year' => 2026]);
        $this->bob->calendarYears()->create(['year' => 2026]);

        $this->assertDatabaseCount('calendar_years', 2);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->alice->calendarYears()->create(['year' => 2026]);
    }

    public function test_owned_by_scope_returns_only_own_records(): void
    {
        $own = $this->alice->calendarYears()->create(['year' => 2025]);
        $this->bob->calendarYears()->create(['year' => 2025]);

        $this->assertEquals([$own->id], CalendarYear::query()->ownedBy($this->alice)->pluck('id')->all());
        $this->assertTrue($own->owner->is($this->alice));
    }

    public function test_policy_allows_only_owner(): void
    {
        $year = $this->alice->calendarYears()->create(['year' => 2026]);

        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertTrue($this->alice->can($ability, $year), $ability);
            $this->assertFalse($this->bob->can($ability, $year), $ability);
        }
    }

    public function test_owner_id_is_not_mass_assignable(): void
    {
        $this->expectException(MassAssignmentException::class);

        CalendarYear::create(['owner_id' => $this->bob->id, 'year' => 2026]);
    }

    public function test_owner_id_cannot_be_changed(): void
    {
        $year = $this->alice->calendarYears()->create(['year' => 2026]);

        $this->expectException(LogicException::class);

        $year->forceFill(['owner_id' => $this->bob->id])->save();
    }

    public function test_seeder_creates_synthetic_accounts_with_current_year(): void
    {
        $this->seed();

        foreach (['demo-a@example.test', 'demo-b@example.test'] as $email) {
            $user = User::query()->where('email', $email)->sole();
            $this->assertTrue($user->calendarYears()->where('year', now()->year)->exists());
        }
    }
}
