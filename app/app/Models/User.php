<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * パスワードは持たず、Google の安定 subject（google_sub）で識別する。
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $google_sub
 */
class User extends Authenticatable
{
    /** google_sub / email_verified_at は forceFill でのみ設定する。 */
    protected $fillable = [
        'name',
        'email',
    ];

    protected $hidden = [
        'google_sub',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
        ];
    }

    /** @return HasMany<CalendarYear, $this> */
    public function calendarYears(): HasMany
    {
        return $this->hasMany(CalendarYear::class, 'owner_id');
    }

    /** @return HasMany<FamilyMember, $this> */
    public function familyMembers(): HasMany
    {
        return $this->hasMany(FamilyMember::class, 'owner_id');
    }

    /** @return HasMany<MedicalProvider, $this> */
    public function medicalProviders(): HasMany
    {
        return $this->hasMany(MedicalProvider::class, 'owner_id');
    }

    /** @return HasMany<Compensation, $this> */
    public function compensations(): HasMany
    {
        return $this->hasMany(Compensation::class, 'owner_id');
    }

    /** @return HasMany<MedicalExpense, $this> */
    public function medicalExpenses(): HasMany
    {
        return $this->hasMany(MedicalExpense::class, 'owner_id');
    }
}
