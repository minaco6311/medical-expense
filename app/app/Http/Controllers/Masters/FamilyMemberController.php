<?php

namespace App\Http\Controllers\Masters;

use App\Models\FamilyMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class FamilyMemberController extends MasterRecordController
{
    protected function modelClass(): string
    {
        return FamilyMember::class;
    }

    protected function routePrefix(): string
    {
        return 'family-members';
    }

    protected function label(): string
    {
        return '家族';
    }

    protected function relation(User $owner): HasMany
    {
        return $owner->familyMembers();
    }

    protected function newRecord(): Model
    {
        return new FamilyMember(['color' => FamilyMember::DEFAULT_COLOR]);
    }

    protected function extraRules(): array
    {
        return [
            'color' => ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
        ];
    }

    protected function extraAttributes(): array
    {
        return ['color' => '表示色'];
    }

    /** @param FamilyMember $record */
    protected function extraCandidateFields(Model $record): array
    {
        return ['color' => $record->color];
    }
}
